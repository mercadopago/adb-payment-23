<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Console\Command\Notification;

use Exception;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use MercadoPago\AdbPayment\Gateway\Response\FetchPaymentHandler;
use MercadoPago\AdbPayment\Model\Console\Command\AbstractModel;
use MercadoPago\AdbPayment\Model\MPApi\Notification;
use MercadoPago\AdbPayment\Model\MPApi\NotificationNotFoundException;
use MercadoPago\AdbPayment\Model\Notification\AppliedPaymentChecker;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Model for Command lines to capture Status on Mercado Pago.
 */
class FetchStatus extends AbstractModel
{
    /**
     * Prefix of the notification id of a payment with a single Mercado Pago payment.
     */
    public const NOTIFICATION_ID_PREFIX = 'P-';

    /**
     * Result of a reconciliation that updated the order from Mercado Pago and saved it.
     */
    public const RESULT_UPDATED = 'updated';

    /**
     * Result of a reconciliation whose Mercado Pago payment is the one the order already has: nothing to update,
     * nothing saved, and not a failure.
     */
    public const RESULT_UNCHANGED = 'unchanged';

    /**
     * Reason logged when the order has no notification id to fetch.
     */
    public const REASON_NO_NOTIFICATION_ID = 'no_notification_id';

    /**
     * Reason logged when the update of the payment fails.
     */
    public const REASON_UPDATE_FAILED = 'payment_update_failed';

    /**
     * Reason logged when Mercado Pago does not know the notification id of the order (HTTP 404).
     */
    public const REASON_NOT_FOUND = 'notification_not_found';

    /**
     * Reason logged when the order changed while a reconciliation fetched it.
     */
    public const REASON_ORDER_CHANGED = 'order_changed_concurrently';

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var OrderFactory
     */
    protected $orderFactory;

    /**
     * @var OrderResource
     */
    protected $orderResource;

    /**
     * @var LoggerInterface
     */
    protected $systemLogger;

    /**
     * @var Notification
     */
    protected $mpApiNotification;

    /**
     * @var AppliedPaymentChecker
     */
    protected $appliedPaymentChecker;

    /**
     * Result of the last fetch: RESULT_UPDATED, RESULT_UNCHANGED or the first REASON_* logged.
     *
     * @var string
     */
    protected $lastResult = self::RESULT_UPDATED;

    /**
     * @param Logger                   $logger
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderFactory             $orderFactory
     * @param OrderResource            $orderResource
     * @param LoggerInterface          $systemLogger
     * @param Notification             $mpApiNotification
     * @param AppliedPaymentChecker    $appliedPaymentChecker
     */
    public function __construct(
        Logger $logger,
        OrderRepositoryInterface $orderRepository,
        OrderFactory $orderFactory,
        OrderResource $orderResource,
        LoggerInterface $systemLogger,
        Notification $mpApiNotification,
        AppliedPaymentChecker $appliedPaymentChecker
    ) {
        parent::__construct(
            $logger
        );
        $this->orderRepository = $orderRepository;
        $this->orderFactory = $orderFactory;
        $this->orderResource = $orderResource;
        $this->systemLogger = $systemLogger;
        $this->mpApiNotification = $mpApiNotification;
        $this->appliedPaymentChecker = $appliedPaymentChecker;
    }

    /**
     * Reconcile the order with Mercado Pago (crons and the console command).
     *
     * @param int $orderId
     *
     * @return string RESULT_UPDATED, RESULT_UNCHANGED (the order already has the payment of Mercado Pago), or the
     *                reason the order was not updated: REASON_NO_NOTIFICATION_ID, REASON_NOT_FOUND,
     *                REASON_UPDATE_FAILED or REASON_ORDER_CHANGED. Nothing is saved unless updated.
     */
    public function reconcile($orderId)
    {
        $this->fetch($orderId);

        return $this->lastResult;
    }

    /**
     * Whether fetch() throws a failed payment update instead of only printing it.
     *
     * @var bool
     */
    private $throwUpdateFailure = false;

    /**
     * Fetch the status for a webhook notification.
     *
     * Same as fetch(), but a failed payment update (for example a timeout of the Mercado Pago API) is
     * thrown instead of being printed, so the notification controller answers 500 and Mercado Pago sends
     * the notification again. Nothing is saved in that case: the order is saved only after the update.
     * The crons and the console command keep calling fetch(), which only prints the failure.
     *
     * @param int    $orderId
     * @param string $notificationId
     *
     * @throws Throwable When the payment update fails (an Exception or a PHP Error).
     *
     * @return Order $order
     */
    public function fetchFromNotification($orderId, $notificationId)
    {
        $this->throwUpdateFailure = true;

        try {
            return $this->fetch($orderId, $notificationId);
        } finally {
            $this->throwUpdateFailure = false;
        }
    }

    /**
     * Command Fetch.
     *
     * Without a notification id (crons and the console command), the notification id saved by a previous
     * notification is used or, when there is none, the one of the Mercado Pago payment of the order. That
     * reconciliation does not save over a change made to the order while it fetched (e.g. by a notification).
     *
     * @param int         $orderId
     * @param string|null $notificationId
     *
     * @return Order $order
     */
    public function fetch($orderId, $notificationId = null)
    {
        $this->lastResult = self::RESULT_UPDATED;
        $this->writeln('Init Fetch Status');
        $isReconciliation = empty($notificationId);
        $persistedVersion = $isReconciliation ? $this->getPersistedVersion($orderId) : null;
        $order = $this->loadOrder($orderId);

        $payment = $order->getPayment();

        if ($isReconciliation) {
            $notificationId = $this->getSavedNotificationId($payment) ?: $this->getPaymentNotificationId($payment);
        }

        if (empty($notificationId)) {
            $message = __('Order %1 has no Mercado Pago payment to fetch the status of.', $orderId);
            $this->writeln('<error>'.$message.'</error>');
            $this->logFailure($orderId, self::REASON_NO_NOTIFICATION_ID);

            return $order;
        }

        $additionalData = (array('notificationId' => $notificationId));
        $additionalData = (object)$additionalData;

        try {
            // A reconciliation of a payment that did not change (a Pix or a boleto pending for days) would only add
            // "There is no update for the payment." to the history on every run: it ends here, without saving.
            if ($isReconciliation && $this->isAlreadyApplied($order, $notificationId)) {
                $this->lastResult = self::RESULT_UNCHANGED;
                $this->writeln(
                    '<info>'.__('Order %1 already has the payment status of Mercado Pago.', $orderId).'</info>'
                );

                return $order;
            }

            $payment->setAdditionalData(json_encode($additionalData));
            $payment->update(true);
        } catch (Throwable $exc) {
            // Also a PHP Error (for example from a response handler): the order is not saved after it either.
            $this->writeln('<error>'.$exc->getMessage().'</error>');
            // The message can carry the body of the remote response: only a controlled reason is logged.
            $this->logFailure($orderId, $this->getFailureReason($exc), get_class($exc));

            if ($this->throwUpdateFailure) {
                throw $exc;
            }

            if ($isReconciliation) {
                // Nothing is saved: the update may have changed the order before it failed. Fetched again next run.
                return $order;
            }

            if (!$exc instanceof Exception) {
                // Only an Exception lets fetch() with a notification id go on and save, as before.
                throw $exc;
            }
        }
        if ($order->getState() === Order::STATE_PAYMENT_REVIEW) {
            if(
                $order->getStatus() === Order::STATE_CLOSED
                || $order->getStatus() === Order::STATE_PROCESSING
                || $order->getStatus() === Order::STATE_COMPLETE
            ) {
                $order = $payment->getOrder();
                $order->setState($order->getStatus());
            } else {
                $order = $payment->getOrder();
                $order->setState(Order::STATE_NEW);
                $order->setStatus('pending');
            }
        }

        $this->writeln(
            '<info>'.
            __(
                'Order %1 - Increment Id %2 - state %3',
                $orderId,
                $order->getIncrementId(),
                $order->getState()
            )
            .'</info>'
        );

        if ($isReconciliation) {
            $this->saveIfUnchanged($orderId, $order, $persistedVersion);
        } else {
            $this->orderRepository->save($order);
        }

        $this->writeln(__('Finished'));

        return $order;
    }

    /**
     * Whether the order already has the status and the payments that Mercado Pago returns for the notification id.
     *
     * Reads the same notification as the payment update; a failure (for example HTTP 404, NotificationNotFoundException)
     * is thrown and handled as a failed update.
     *
     * @param Order  $order
     * @param string $notificationId
     *
     * @return bool
     */
    protected function isAlreadyApplied($order, $notificationId)
    {
        $data = $this->mpApiNotification->get((string) $notificationId, (string) ($order->getStoreId() ?: 0));

        return is_array($data)
            && $this->appliedPaymentChecker->isApplied($data[FetchPaymentHandler::STATUS] ?? null, $order, $data);
    }

    /**
     * Load a new instance of the order.
     *
     * The order repository can return the instance a notification has just changed in memory: the Checkout Pro
     * notification leaves the child transaction pending in it, and the capture would then keep the invoice open.
     *
     * @param int $orderId
     *
     * @return Order
     *
     * @throws NoSuchEntityException
     */
    protected function loadOrder($orderId)
    {
        /** @var Order $order */
        $order = $this->orderFactory->create();
        $order->load($orderId);

        if (!$order->getId()) {
            throw NoSuchEntityException::singleField('entity_id', $orderId);
        }

        return $order;
    }

    /**
     * Save the reconciled order only when the persisted order did not change since it was loaded.
     *
     * The persisted version is read again with a row lock, so a notification can not save between the check and
     * the save. When it changed, nothing is saved and the order is fetched again on the next run.
     *
     * @param int    $orderId
     * @param Order  $order
     * @param string $persistedVersion
     *
     * @return bool
     */
    protected function saveIfUnchanged($orderId, $order, $persistedVersion)
    {
        // The transaction is the one of the order resource, so the after-commit callbacks of the save still run.
        $this->orderResource->beginTransaction();

        try {
            if ($this->getPersistedVersion($orderId, true) !== $persistedVersion) {
                $this->orderResource->rollBack();
                $this->writeln('<error>'.__('Order %1 changed while its status was fetched.', $orderId).'</error>');
                $this->logFailure($orderId, self::REASON_ORDER_CHANGED);

                return false;
            }

            $this->orderRepository->save($order);
            $this->orderResource->commit();
        } catch (Throwable $exc) {
            $this->orderResource->rollBack();

            throw $exc;
        }

        return true;
    }

    /**
     * Version of the persisted order: the fields a payment update or a notification changes.
     *
     * @param int  $orderId
     * @param bool $lock
     *
     * @return string
     */
    protected function getPersistedVersion($orderId, $lock = false)
    {
        $connection = $this->orderResource->getConnection();
        $select = $connection->select()
            ->from(
                ['so' => $this->orderResource->getMainTable()],
                ['state', 'status', 'total_paid', 'base_total_paid', 'total_invoiced', 'updated_at']
            )
            ->joinLeft(
                ['sop' => $this->orderResource->getTable('sales_order_payment')],
                'sop.parent_id = so.entity_id',
                ['last_trans_id', 'amount_paid', 'base_amount_paid', 'additional_information', 'additional_data']
            )
            ->where('so.entity_id = ?', $orderId)
            ->forUpdate($lock);

        return (string) json_encode($connection->fetchRow($select));
    }

    /**
     * Log a fetch that did not update the order, with a controlled reason.
     *
     * @param int         $orderId
     * @param string      $reason
     * @param string|null $exception
     *
     * @return void
     */
    protected function logFailure($orderId, $reason, $exception = null)
    {
        if ($this->lastResult === self::RESULT_UPDATED) {
            $this->lastResult = $reason;
        }

        $data = [
            'order_id' => $orderId,
            'reason'   => $reason,
        ];

        if ($exception) {
            // Not 'exception': Magento's system log handler sends a record with that key to exception.log.
            $data['exception_class'] = $exception;
        }

        // The system log keeps it also with the payment debug off; only the order id, the reason and the class.
        $this->systemLogger->warning('Mercado Pago order status not updated', $data);
    }

    /**
     * Controlled reason of a failed payment update.
     *
     * @param Throwable $exc
     *
     * @return string
     */
    protected function getFailureReason(Throwable $exc)
    {
        return $exc instanceof NotificationNotFoundException ? self::REASON_NOT_FOUND : self::REASON_UPDATE_FAILED;
    }

    /**
     * Notification id saved in the payment by a previous notification.
     *
     * @param Payment $payment
     *
     * @return string|null
     */
    protected function getSavedNotificationId($payment)
    {
        $additionalData = json_decode((string) $payment->getAdditionalData(), false);

        if (is_object($additionalData) && !empty($additionalData->notificationId)) {
            return (string) $additionalData->notificationId;
        }

        return null;
    }

    /**
     * Notification id of the Mercado Pago payment of the order (Pix, Boleto, PSE and Webpay have one payment).
     *
     * @param Payment $payment
     *
     * @return string|null
     */
    protected function getPaymentNotificationId($payment)
    {
        $mpPaymentId = (string) $payment->getAdditionalInformation('mp_payment_id');

        if (!ctype_digit($mpPaymentId)) {
            return null;
        }

        return self::NOTIFICATION_ID_PREFIX.$mpPaymentId;
    }
}
