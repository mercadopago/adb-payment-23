<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Cron;

use Magento\Framework\FlagManager;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use MercadoPago\AdbPayment\Gateway\Config\ConfigCheckoutPro;
use MercadoPago\AdbPayment\Model\MPApi\PreferenceExpiration;
use MercadoPago\AdbPayment\Model\Order\CancellationVerifier;
use MercadoPago\AdbPayment\Observer\OrderCancelAfterObserver;
use Psr\Log\LoggerInterface;

/**
 * CronTab for cancel Checkout Pro.
 *
 * Cancels the Checkout Pro orders still in state new after the expiration date, only when
 * CancellationVerifier, which reads the order payments on Mercado Pago, allows it.
 *
 * Orders are read in batches of BATCH_SIZE by ascending entity_id, after a cursor kept in the flag table,
 * so the orders preserved in one run do not fill the next batch and every expired order is evaluated again
 * over the runs. The cursor walks laps: when a lap starts (cursor 0), the highest entity_id of sales_order
 * is saved with the cursor and the lap reads only the orders up to it, so the orders created later wait for
 * the next lap and every lap ends, even when more orders expire than a run evaluates. Each run drains batch
 * after batch until one of these happens:
 * - no more orders in the lap (a batch shorter than the limit): the cursor goes back to 0, so the preserved
 *   orders are evaluated again in the next run, in a new lap (STOP_NO_MORE_ORDERS);
 * - the time budget of the run is over (STOP_TIME_BUDGET_REACHED);
 * - MAX_CONSECUTIVE_LOOKUP_FAILURES lookups on Mercado Pago failed in a row (STOP_CONSECUTIVE_LOOKUP_FAILURES);
 * - the selection failed (STOP_QUERY_FAILED).
 * Except for the first one, the cursor stays after the last order evaluated and the next run goes on from it,
 * in the same lap.
 *
 * An order is canceled only if, read again under a row lock, it is still new, Checkout Pro, expired, on the
 * same preference and with the same payment data seen before Mercado Pago was queried (see
 * getPaymentSnapshot()). Its preference is expired on Mercado Pago only after the commit.
 *
 * Besides the payment debug log, failures go to the system log (PSR logger, warning), also with the payment
 * debug off: an order preserved by a failure (FAILURE_MESSAGES), a preference not expired, a selection or
 * cursor failure, and a summary of the run when an order failed or the run stopped on failures
 * (FAILURE_STOPS). Only the order id, a fixed reason, counters and the exception class are logged, never a
 * payload or an exception message; the class goes in 'exception_class', not 'exception', which Magento's
 * system log handler sends to exception.log. Same entries and names as the newer-Magento module.
 *
 * No logging failure (payment debug log or system log) changes the run: both are written through helpers that
 * never throw (logDebug(), warn()), and after a committed cancellation the preference is expired before
 * anything is logged.
 */
class CancelCheckoutPro
{
    /**
     * Number of orders read per batch.
     */
    public const BATCH_SIZE = 100;

    /**
     * Seconds after which a run stops starting new evaluations.
     */
    public const TIME_BUDGET_SECONDS = 900;

    /**
     * Lookups on Mercado Pago failed in a row after which the run stops.
     */
    public const MAX_CONSECUTIVE_LOOKUP_FAILURES = 10;

    /**
     * Verification messages of a lookup on Mercado Pago that failed.
     */
    public const LOOKUP_FAILURE_MESSAGES = [
        CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_FAILED,
        CancellationVerifier::MESSAGE_PAYMENT_LOOKUP_FAILED,
    ];

    /**
     * Stop reason: every eligible order of the lap was evaluated; the cursor goes back to 0.
     */
    public const STOP_NO_MORE_ORDERS = 'no_more_orders';

    /**
     * Stop reason: the time budget of the run is over.
     */
    public const STOP_TIME_BUDGET_REACHED = 'time_budget_reached';

    /**
     * Stop reason: too many lookups on Mercado Pago failed in a row.
     */
    public const STOP_CONSECUTIVE_LOOKUP_FAILURES = 'consecutive_lookup_failures';

    /**
     * Stop reason: the selection of the orders failed.
     */
    public const STOP_QUERY_FAILED = 'query_failed';

    /**
     * Flag (table flag) with the position of the run in the lap: CURSOR_LAST_ID and CURSOR_MAX_ID.
     */
    public const CURSOR_FLAG_CODE = 'mercadopago_cancel_checkout_pro_cursor';

    /**
     * Cursor key: entity_id of the last order evaluated; 0 starts from the beginning.
     */
    public const CURSOR_LAST_ID = 'last_id';

    /**
     * Cursor key: highest entity_id read in the lap, fixed when the lap starts; null starts a new lap.
     */
    public const CURSOR_MAX_ID = 'max_id';

    /**
     * Result when the order changed while Mercado Pago was being queried.
     */
    public const MESSAGE_ORDER_CHANGED = 'order_changed_during_evaluation';

    /**
     * Result when the order could not be evaluated or saved; nothing is changed.
     */
    public const MESSAGE_EVALUATION_FAILED = 'evaluation_failed';

    /**
     * Result when Magento does not allow the cancellation (Order::canCancel() is false, or the order did not
     * reach the canceled state); nothing is saved. Same name as the newer-Magento module.
     */
    public const MESSAGE_ORDER_NOT_CANCELLABLE = 'order_not_cancellable';

    /**
     * Messages of an order preserved because something failed, logged also with the payment debug off.
     */
    public const FAILURE_MESSAGES = [
        CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_FAILED,
        CancellationVerifier::MESSAGE_PAYMENT_LOOKUP_FAILED,
        CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_INCOMPLETE,
        CancellationVerifier::MESSAGE_PAYMENT_RESPONSE_INCOMPLETE,
        CancellationVerifier::MESSAGE_PAYMENT_CREDENTIALS_UNAVAILABLE,
        self::MESSAGE_EVALUATION_FAILED,
    ];

    /**
     * Stop reasons after which the run summary goes to the system log even without a failed order.
     */
    public const FAILURE_STOPS = [self::STOP_CONSECUTIVE_LOOKUP_FAILURES, self::STOP_QUERY_FAILED];

    /**
     * Reason logged when the preference of a canceled order could not be expired (same name as the newer-Magento
     * module).
     */
    public const REASON_PREFERENCE_NOT_EXPIRED = 'preference_expiration_failed';

    /**
     * Messages of an order canceled by the cron.
     */
    public const CANCELED_MESSAGES = [
        CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT,
        CancellationVerifier::MESSAGE_ALL_KNOWN_PAYMENTS_TERMINAL,
    ];

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var ConfigCheckoutPro
     */
    protected $configCheckoutPro;

    /**
     * @var CollectionFactory
     */
    protected $collectionFactory;

    /**
     * @var CancellationVerifier
     */
    protected $cancellationVerifier;

    /**
     * @var OrderFactory
     */
    protected $orderFactory;

    /**
     * @var OrderResource
     */
    protected $orderResource;

    /**
     * @var FlagManager
     */
    protected $flagManager;

    /**
     * @var PreferenceExpiration
     */
    protected $preferenceExpiration;

    /**
     * @var LoggerInterface
     */
    protected $systemLogger;

    /**
     * @var int
     */
    protected $batchSize;

    /**
     * @var int
     */
    protected $timeBudgetSeconds;

    /**
     * @var int
     */
    protected $maxConsecutiveLookupFailures;

    /**
     * Constructor.
     *
     * @param Logger               $logger
     * @param ConfigCheckoutPro    $configCheckoutPro
     * @param CollectionFactory    $collectionFactory
     * @param CancellationVerifier $cancellationVerifier
     * @param OrderFactory         $orderFactory
     * @param OrderResource        $orderResource
     * @param FlagManager          $flagManager
     * @param PreferenceExpiration $preferenceExpiration
     * @param LoggerInterface      $systemLogger
     * @param int                  $batchSize
     * @param int                  $timeBudgetSeconds
     * @param int                  $maxConsecutiveLookupFailures
     */
    public function __construct(
        Logger $logger,
        ConfigCheckoutPro $configCheckoutPro,
        CollectionFactory $collectionFactory,
        CancellationVerifier $cancellationVerifier,
        OrderFactory $orderFactory,
        OrderResource $orderResource,
        FlagManager $flagManager,
        PreferenceExpiration $preferenceExpiration,
        LoggerInterface $systemLogger,
        int $batchSize = self::BATCH_SIZE,
        int $timeBudgetSeconds = self::TIME_BUDGET_SECONDS,
        int $maxConsecutiveLookupFailures = self::MAX_CONSECUTIVE_LOOKUP_FAILURES
    ) {
        $this->logger = $logger;
        $this->configCheckoutPro = $configCheckoutPro;
        $this->collectionFactory = $collectionFactory;
        $this->cancellationVerifier = $cancellationVerifier;
        $this->orderFactory = $orderFactory;
        $this->orderResource = $orderResource;
        $this->flagManager = $flagManager;
        $this->preferenceExpiration = $preferenceExpiration;
        $this->systemLogger = $systemLogger;
        $this->batchSize = max(1, $batchSize);
        $this->timeBudgetSeconds = max(1, $timeBudgetSeconds);
        $this->maxConsecutiveLookupFailures = max(1, $maxConsecutiveLookupFailures);
    }

    /**
     * Execute the cron.
     *
     * @return void
     */
    public function execute()
    {
        $startedAt = $this->getCurrentTime();
        $expiration = $this->configCheckoutPro->getExpiredPaymentDate();

        try {
            [$cursor, $maxId] = $this->getCursor();

            if ($maxId === null) {
                // A new lap: the orders created from now on wait for the next one.
                $maxId = $this->getMaxEntityId();
            }
        } catch (\Throwable $exc) {
            $this->logQueryFailure($exc);

            return;
        }

        $run = [
            'batches'   => 0,
            'evaluated' => 0,
            'canceled'  => 0,
            'failures'  => 0,
            'failed'    => 0,
            'last_id'   => $cursor,
        ];
        $stopReason = null;

        while ($stopReason === null) {
            if ($this->isTimeBudgetOver($startedAt)) {
                $stopReason = self::STOP_TIME_BUDGET_REACHED;
                break;
            }

            try {
                $orders = $this->loadBatch($expiration, $run['last_id'], $maxId);
            } catch (\Throwable $exc) {
                $this->logQueryFailure($exc);
                $stopReason = self::STOP_QUERY_FAILED;
                break;
            }

            $run['batches']++;
            $stopReason = $this->processBatch($orders, $expiration, $startedAt, $run);

            if ($stopReason === null && count($orders) < $this->batchSize) {
                $stopReason = self::STOP_NO_MORE_ORDERS;
            }
        }

        $lapEnded = $stopReason === self::STOP_NO_MORE_ORDERS;
        $nextCursor = $lapEnded ? 0 : $run['last_id'];
        $this->saveCursor($nextCursor, $lapEnded ? null : $maxId);

        $this->logDebug([
            'fetch'       => 'Checkout Pro cancellation run',
            'cursor'      => $cursor,
            'max_id'      => $maxId,
            'batches'     => $run['batches'],
            'evaluated'   => $run['evaluated'],
            'canceled'    => $run['canceled'],
            'next'        => $nextCursor,
            'stop_reason' => $stopReason,
        ]);

        $this->logRunSummary([
            'method'          => ConfigCheckoutPro::METHOD,
            'cursor'          => $cursor,
            'max_id'          => $maxId,
            'batches'         => $run['batches'],
            'evaluated'       => $run['evaluated'],
            'cancelled'       => $run['canceled'],
            'failed'          => $run['failed'],
            'next'            => $nextCursor,
            'stop_reason'     => $stopReason,
            'elapsed_seconds' => (int) round($this->getCurrentTime() - $startedAt),
        ]);
    }

    /**
     * Summary of the run in the system log, also with the payment debug off, when an order was preserved by a
     * failure or the run stopped on failures (FAILURE_STOPS).
     *
     * @param array $summary
     *
     * @return void
     */
    protected function logRunSummary(array $summary): void
    {
        if ($summary['failed'] > 0 || in_array($summary['stop_reason'], self::FAILURE_STOPS, true)) {
            $this->warn('Mercado Pago expired order cancellation: orders preserved after a failure', $summary);
        }
    }

    /**
     * Evaluate the orders of one batch, in order, updating the run counters.
     *
     * @param Order[] $orders
     * @param string  $expiration
     * @param float   $startedAt
     * @param array   $run        batches, evaluated, canceled, failures (lookups failed in a row) and last_id
     *
     * @return string|null the stop reason, or null when the whole batch was evaluated
     */
    protected function processBatch(array $orders, string $expiration, float $startedAt, array &$run): ?string
    {
        foreach ($orders as $order) {
            if ($this->isTimeBudgetOver($startedAt)) {
                return self::STOP_TIME_BUDGET_REACHED;
            }

            $run['evaluated']++;
            $run['last_id'] = max($run['last_id'], (int) $order->getEntityId());
            $message = $this->processOrder($order, $expiration);

            if (in_array($message, self::CANCELED_MESSAGES, true)) {
                $run['canceled']++;
            }

            if (in_array($message, self::FAILURE_MESSAGES, true)) {
                $run['failed']++;
            }

            $run['failures'] = in_array($message, self::LOOKUP_FAILURE_MESSAGES, true) ? $run['failures'] + 1 : 0;

            if ($run['failures'] >= $this->maxConsecutiveLookupFailures) {
                return self::STOP_CONSECUTIVE_LOOKUP_FAILURES;
            }
        }

        return null;
    }

    /**
     * Whether the run used up its time budget.
     *
     * @param float $startedAt
     *
     * @return bool
     */
    protected function isTimeBudgetOver(float $startedAt): bool
    {
        return $this->getCurrentTime() - $startedAt >= $this->timeBudgetSeconds;
    }

    /**
     * Current time in seconds; a method so that the tests control the clock.
     *
     * @return float
     */
    protected function getCurrentTime(): float
    {
        return microtime(true);
    }

    /**
     * Log a failure to read the cursor or to select the orders.
     *
     * @param \Throwable $exc
     *
     * @return void
     */
    protected function logQueryFailure(\Throwable $exc): void
    {
        $this->logDebug([
            'fetch' => 'Cancel Checkout Pro query failed',
            'error' => get_class($exc),
        ]);
        $this->warn(
            'Mercado Pago expired order cancellation query failed',
            ['method' => ConfigCheckoutPro::METHOD, 'exception_class' => get_class($exc)]
        );
    }

    /**
     * Entry of the payment debug log (payment.log). Never throws: a logging failure must not change what the
     * cron does, such as preserving an order, skipping the expiration of a committed cancellation or stopping
     * the batch.
     *
     * @param array $data
     *
     * @return void
     */
    protected function logDebug(array $data): void
    {
        try {
            $this->logger->debug($data);
        } catch (\Throwable $exc) {
            return;
        }
    }

    /**
     * Warning in the system log, written also with the payment debug off. Never throws: a logging failure must
     * not change what the cron does.
     *
     * @param string $message fixed message
     * @param array  $context ids, fixed reasons, counters and exception class only
     *
     * @return void
     */
    protected function warn(string $message, array $context): void
    {
        try {
            $this->systemLogger->warning($message, $context);
        } catch (\Throwable $exc) {
            return;
        }
    }

    /**
     * An order preserved because something failed, in the system log (also with the payment debug off).
     *
     * @param mixed       $orderId
     * @param string      $reason         a FAILURE_MESSAGES code
     * @param string|null $exceptionClass
     *
     * @return void
     */
    protected function logOrderFailure($orderId, string $reason, ?string $exceptionClass = null): void
    {
        $context = ['order_id' => (int) $orderId, 'reason' => $reason];

        if ($exceptionClass !== null) {
            $context['exception_class'] = $exceptionClass;
        }

        $this->warn(
            'Mercado Pago expired order cancellation: order preserved after a failure',
            $context
        );
    }

    /**
     * Verify the order on Mercado Pago and cancel it when allowed.
     *
     * Never throws: an error keeps the order (MESSAGE_EVALUATION_FAILED) and the batch goes on.
     *
     * @param Order  $order
     * @param string $expiration
     *
     * @return string the verification message, MESSAGE_ORDER_CHANGED or MESSAGE_EVALUATION_FAILED
     */
    public function processOrder($order, string $expiration): string
    {
        $orderId = $order->getEntityId();
        $preferenceToExpire = null;

        try {
            // What the order holds before Mercado Pago is queried; compared again under the lock.
            $observed = $this->getPaymentSnapshot($order);
            $verification = $this->cancellationVerifier->verify($order);

            $this->logDebug([
                'fetch'    => 'Checkout Pro cancellation evaluation',
                'order_id' => $orderId,
                'value'    => $verification['value'],
                'message'  => $verification['message'],
            ]);

            if (!$verification['allowed']) {
                if (in_array($verification['message'], self::FAILURE_MESSAGES, true)) {
                    $this->logOrderFailure($orderId, $verification['message']);
                }

                return $verification['message'];
            }

            $skipped = $this->cancelIfUnchanged($order, $expiration, $observed, $preferenceToExpire);

            if ($skipped !== null) {
                $this->logDebug([
                    'fetch'    => 'Checkout Pro cancellation skipped',
                    'order_id' => $orderId,
                    'value'    => CancellationVerifier::VALUE_PRESERVED,
                    'message'  => $skipped,
                ]);

                if (in_array($skipped, self::FAILURE_MESSAGES, true)) {
                    $this->logOrderFailure($orderId, $skipped);
                }

                return $skipped;
            }
        } catch (\Throwable $exc) {
            $this->logDebug([
                'fetch'    => 'Cancel Checkout Pro failed',
                'order_id' => $orderId,
                'value'    => CancellationVerifier::VALUE_PRESERVED,
                'message'  => self::MESSAGE_EVALUATION_FAILED,
                'error'    => get_class($exc),
            ]);
            $this->logOrderFailure($orderId, self::MESSAGE_EVALUATION_FAILED, get_class($exc));

            return self::MESSAGE_EVALUATION_FAILED;
        }

        // The cancellation is committed: expire the preference first, then log.
        if ($preferenceToExpire !== null) {
            $this->expirePreference($order, $preferenceToExpire);
        }

        $this->logDebug([
            'fetch'    => 'Cancel Order Id '.$orderId,
            'order_id' => $orderId,
            'message'  => $verification['message'],
        ]);

        return $verification['message'];
    }

    /**
     * Payment data that a notification changes even when the order stays new, compared under the lock.
     *
     * A notified payment adds its id as the last transaction of the order payment, and the payment update
     * writes the ids and statuses of the Mercado Pago payments in the payment information.
     *
     * @param Order $order
     *
     * @return array
     */
    protected function getPaymentSnapshot($order): array
    {
        $payment = $order->getPayment();

        return [
            'status'                 => (string) $order->getStatus(),
            'has_payment'            => (bool) $payment,
            'last_trans_id'          => $payment ? (string) $payment->getLastTransId() : '',
            'additional_information' => $payment ? (array) $payment->getAdditionalInformation() : [],
            'additional_data'        => $payment ? (string) $payment->getAdditionalData() : '',
        ];
    }

    /**
     * Read the order again under a lock of the order and payment rows (SELECT ... FOR UPDATE) and cancel it if
     * nothing changed.
     *
     * The transaction is the order resource's, so the after-commit callbacks of the save still run.
     * Any error rolls it back and is thrown to the caller. Inside the transaction, the order_cancel_after
     * observer does not call Mercado Pago: the preference it would expire comes back in
     * $preferenceToExpire, set only after the commit.
     *
     * Magento may refuse the cancellation without an error (Order::cancel() does nothing when canCancel()
     * is false): canCancel() is checked before the payment is voided, and the order is saved only when it
     * reached the canceled state; otherwise the transaction is rolled back.
     *
     * @param Order       $evaluated
     * @param string      $expiration
     * @param array       $observed           see getPaymentSnapshot()
     * @param string|null $preferenceToExpire
     *
     * @return string|null null when the order was canceled; MESSAGE_ORDER_CHANGED or
     *                     MESSAGE_ORDER_NOT_CANCELLABLE when it was not touched
     */
    protected function cancelIfUnchanged($evaluated, string $expiration, array $observed, &$preferenceToExpire): ?string
    {
        $orderId = (int) $evaluated->getEntityId();
        $this->orderResource->beginTransaction();

        try {
            // Locks the order and its payment rows: a notification that writes only the payment waits too.
            $connection = $this->orderResource->getConnection();
            $connection->fetchOne(
                $connection->select()
                    ->from(['so' => $this->orderResource->getMainTable()], ['entity_id'])
                    ->join(
                        ['sop' => $this->orderResource->getTable('sales_order_payment')],
                        'sop.parent_id = so.entity_id',
                        []
                    )
                    ->where('so.entity_id = ?', $orderId)
                    ->forUpdate(true)
            );

            /** @var Order $current */
            $current = $this->orderFactory->create()->load($orderId);

            if (!$this->isStillCancelable($current, $evaluated, $expiration)
                || $this->getPaymentSnapshot($current) !== $observed
            ) {
                $this->orderResource->rollBack();

                return self::MESSAGE_ORDER_CHANGED;
            }

            if (!$current->canCancel()) {
                $this->orderResource->rollBack();

                return self::MESSAGE_ORDER_NOT_CANCELLABLE;
            }

            $current->setData(OrderCancelAfterObserver::DEFER_PREFERENCE_EXPIRATION, true);
            $this->cancelOrder($current);

            if ($current->getState() !== Order::STATE_CANCELED) {
                // Magento refused the transition without an error: nothing is saved.
                $this->orderResource->rollBack();

                return self::MESSAGE_ORDER_NOT_CANCELLABLE;
            }

            $current->save();
            $this->orderResource->commit();
        } catch (\Throwable $exc) {
            $this->orderResource->rollBack();

            throw $exc;
        }

        $preference = $current->getData(OrderCancelAfterObserver::PREFERENCE_TO_EXPIRE);
        $preferenceToExpire = is_scalar($preference) && (string) $preference !== '' ? (string) $preference : null;

        return null;
    }

    /**
     * Expire the preference of an order already canceled, so that it can no longer be paid.
     *
     * Runs after the commit, with the time limits of the payment queries. A failure is logged and keeps the
     * cancellation, as when the order_cancel_after observer expires it.
     *
     * @param Order  $order
     * @param string $preferenceId
     *
     * @return void
     */
    protected function expirePreference($order, string $preferenceId): void
    {
        try {
            // The credential of the order's environment and the limits of the payment queries.
            $this->preferenceExpiration->expire($preferenceId, $this->cancellationVerifier->getQueryHeaders($order));
        } catch (\Throwable $exc) {
            $this->logDebug([
                'fetch'    => 'Checkout Pro preference not expired',
                'order_id' => $order->getEntityId(),
                'error'    => get_class($exc),
            ]);
            $this->warn('Mercado Pago expired order cancellation: preference not expired', [
                'order_id'        => (int) $order->getEntityId(),
                'reason'          => self::REASON_PREFERENCE_NOT_EXPIRED,
                'exception_class' => get_class($exc),
            ]);
        }
    }

    /**
     * Whether the order read again from the database is still new, Checkout Pro, expired and on the same preference.
     *
     * A notification processed while Mercado Pago was being queried must not be overwritten.
     *
     * @param Order  $current
     * @param Order  $evaluated
     * @param string $expiration
     *
     * @return bool
     */
    protected function isStillCancelable($current, $evaluated, string $expiration): bool
    {
        if (!$current->getEntityId() || $current->getEntityId() != $evaluated->getEntityId()) {
            return false;
        }

        if ($current->getState() !== Order::STATE_NEW) {
            return false;
        }

        $payment = $current->getPayment();

        if (!$payment || $payment->getMethod() !== ConfigCheckoutPro::METHOD) {
            return false;
        }

        if ((string) $current->getExtOrderId() !== (string) $evaluated->getExtOrderId()) {
            return false;
        }

        $createdAt = (string) $current->getCreatedAt();

        return $createdAt !== '' && strcmp($createdAt, $expiration) <= 0;
    }

    /**
     * Cancel the order in Magento, without saving it.
     *
     * @param Order $order
     *
     * @return void
     */
    protected function cancelOrder($order)
    {
        $amount = $order->getTotalDue();
        $baseAmount = $order->getBaseTotalDue();
        $payment = $order->getPayment();
        $payment->setPreparedMessage(__('Order Canceled.'));
        $payment->registerVoidNotification($amount);
        $payment->setIsTransactionApproved(false);
        $payment->setIsTransactionDenied(true);
        $payment->setIsTransactionPending(false);
        $payment->setIsInProcess(true);
        $payment->setIsTransactionClosed(true);
        $payment->setShouldCloseParentTransaction(true);
        $payment->setAmountCanceled($amount);
        $payment->setBaseAmountCanceled($baseAmount);
        $order->cancel();
    }

    /**
     * Load one batch of expired orders after the cursor, up to the highest entity_id of the lap.
     *
     * @param string $expiration
     * @param int    $cursor
     * @param int    $maxId
     *
     * @return Order[]
     */
    protected function loadBatch(string $expiration, int $cursor, int $maxId): array
    {
        $orders = [];

        foreach ($this->getExpiredOrders($expiration, $cursor, $maxId) as $order) {
            $orders[] = $order;
        }

        return $orders;
    }

    /**
     * Expired Checkout Pro orders in state new after the cursor and up to the highest entity_id of the lap,
     * by ascending entity_id, limited to one batch.
     *
     * @param string $expiration
     * @param int    $cursor
     * @param int    $maxId
     *
     * @return \Magento\Sales\Model\ResourceModel\Order\Collection
     */
    protected function getExpiredOrders(string $expiration, int $cursor, int $maxId)
    {
        $orders = $this->collectionFactory->create()
                    ->addFieldToFilter('state', Order::STATE_NEW)
                    ->addAttributeToFilter('created_at', [
                        'lteq' => $expiration,
                    ]);

        $orders->getSelect()
                ->join(
                    ['sop' => 'sales_order_payment'],
                    'main_table.entity_id = sop.parent_id',
                    ['method']
                )
                ->where('sop.method = ?', ConfigCheckoutPro::METHOD)
                ->where('main_table.entity_id > ?', $cursor)
                ->where('main_table.entity_id <= ?', $maxId);

        $orders->setOrder('main_table.entity_id', 'ASC')
                ->setPageSize($this->batchSize)
                ->setCurPage(1);

        return $orders;
    }

    /**
     * Where this run starts: the entity_id after which it reads, and the highest entity_id of the lap, or
     * null when a new lap starts.
     *
     * A cursor saved as a number (before the lap was saved with it) goes on from it in a new lap.
     *
     * @return array [int $cursor, int|null $maxId]
     */
    protected function getCursor(): array
    {
        $data = $this->flagManager->getFlagData(self::CURSOR_FLAG_CODE);

        if (!is_array($data)) {
            return [$this->toPositiveInt($data), null];
        }

        $cursor = $this->toPositiveInt(isset($data[self::CURSOR_LAST_ID]) ? $data[self::CURSOR_LAST_ID] : null);
        $maxId = $this->toPositiveInt(isset($data[self::CURSOR_MAX_ID]) ? $data[self::CURSOR_MAX_ID] : null);

        if ($maxId === 0 || $cursor >= $maxId) {
            return [0, null];
        }

        return [$cursor, $maxId];
    }

    /**
     * The value as a positive integer, or 0.
     *
     * @param mixed $value
     *
     * @return int
     */
    protected function toPositiveInt($value): int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : 0;
    }

    /**
     * Highest entity_id of sales_order, the end of the lap that starts.
     *
     * @return int
     */
    protected function getMaxEntityId(): int
    {
        $connection = $this->orderResource->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()->from($this->orderResource->getMainTable(), ['max_id' => 'MAX(entity_id)'])
        );
    }

    /**
     * Save where the next run starts. If it fails, the next run starts again from the same cursor.
     *
     * @param int      $cursor
     * @param int|null $maxId  null starts a new lap in the next run
     *
     * @return void
     */
    protected function saveCursor(int $cursor, ?int $maxId): void
    {
        try {
            $this->flagManager->saveFlag(
                self::CURSOR_FLAG_CODE,
                [self::CURSOR_LAST_ID => $cursor, self::CURSOR_MAX_ID => $maxId]
            );
        } catch (\Throwable $exc) {
            $this->logDebug([
                'fetch' => 'Checkout Pro cancellation cursor not saved',
                'error' => get_class($exc),
            ]);
            $this->warn(
                'Mercado Pago expired order cancellation cursor not saved',
                ['method' => ConfigCheckoutPro::METHOD, 'exception_class' => get_class($exc)]
            );
        }
    }
}
