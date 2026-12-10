<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Cron;

use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use MercadoPago\AdbPayment\Model\Console\Command\Notification\FetchStatus;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Status reconciliation of the orders of one payment method still in state new.
 *
 * The orders are read in batches of BATCH_SIZE ids by ascending entity_id, after a cursor kept in the flag table.
 * When a lap starts (cursor 0), the highest entity_id of sales_order is saved with the cursor and the lap reads
 * only the orders up to it, so every lap ends and every order is fetched again over the runs, the oldest first.
 * Each run drains batch after batch until:
 * - no more orders in the lap (a batch shorter than the limit): the cursor goes back to 0 (STOP_NO_MORE_ORDERS);
 * - the time budget of the run is over (STOP_TIME_BUDGET_REACHED);
 * - MAX_CONSECUTIVE_FAILURES fetches failed in a row, e.g. invalid credentials or Mercado Pago down
 *   (STOP_CONSECUTIVE_FAILURES);
 * - the selection failed (STOP_QUERY_FAILED).
 * Except for the first one, the cursor stays after the last order fetched and the next run goes on from it.
 * A failed order stays new and is fetched again in the next lap. Failures go to the system log (warning), also
 * with the payment debug off, with only the order id, a controlled reason and the exception class.
 * The class goes in 'exception_class', not 'exception': Magento's system log handler sends a record with that
 * key to exception.log.
 */
abstract class AbstractFetchOrderStatus
{
    /**
     * Number of orders read per batch.
     */
    public const BATCH_SIZE = 100;

    /**
     * Seconds after which a run stops starting new fetches.
     */
    public const TIME_BUDGET_SECONDS = 900;

    /**
     * Fetches failed in a row after which the run stops.
     */
    public const MAX_CONSECUTIVE_FAILURES = 10;

    /**
     * Stop reason: every order of the lap was fetched; the cursor goes back to 0.
     */
    public const STOP_NO_MORE_ORDERS = 'no_more_orders';

    /**
     * Stop reason: the time budget of the run is over.
     */
    public const STOP_TIME_BUDGET_REACHED = 'time_budget_reached';

    /**
     * Stop reason: too many fetches failed in a row.
     */
    public const STOP_CONSECUTIVE_FAILURES = 'consecutive_failures';

    /**
     * Stop reason: the selection of the orders failed.
     */
    public const STOP_QUERY_FAILED = 'query_failed';

    /**
     * Result of an order whose fetch threw an exception.
     */
    public const RESULT_EXCEPTION = 'exception';

    /**
     * Cursor key: entity_id of the last order fetched; 0 starts from the beginning.
     */
    public const CURSOR_LAST_ID = 'last_id';

    /**
     * Cursor key: highest entity_id read in the lap, fixed when the lap starts; null starts a new lap.
     */
    public const CURSOR_MAX_ID = 'max_id';

    /**
     * Results that count as a general failure for STOP_CONSECUTIVE_FAILURES (invalid credentials, Mercado Pago
     * down, timeout). An order Mercado Pago does not know (FetchStatus::REASON_NOT_FOUND, HTTP 404), without a
     * notification id or changed meanwhile fails alone and does not count.
     */
    public const FAILURE_RESULTS = [
        FetchStatus::REASON_UPDATE_FAILED,
        self::RESULT_EXCEPTION,
    ];

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var FetchStatus
     */
    protected $fetchStatus;

    /**
     * @var CollectionFactory
     */
    protected $collectionFactory;

    /**
     * @var FlagManager
     */
    protected $flagManager;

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
    protected $maxConsecutiveFailures;

    /**
     * Constructor.
     *
     * @param Logger            $logger
     * @param FetchStatus       $fetchStatus
     * @param CollectionFactory $collectionFactory
     * @param FlagManager       $flagManager
     * @param LoggerInterface   $systemLogger
     * @param int               $batchSize
     * @param int               $timeBudgetSeconds
     * @param int               $maxConsecutiveFailures
     */
    public function __construct(
        Logger $logger,
        FetchStatus $fetchStatus,
        CollectionFactory $collectionFactory,
        FlagManager $flagManager,
        LoggerInterface $systemLogger,
        int $batchSize = self::BATCH_SIZE,
        int $timeBudgetSeconds = self::TIME_BUDGET_SECONDS,
        int $maxConsecutiveFailures = self::MAX_CONSECUTIVE_FAILURES
    ) {
        $this->logger = $logger;
        $this->fetchStatus = $fetchStatus;
        $this->collectionFactory = $collectionFactory;
        $this->flagManager = $flagManager;
        $this->systemLogger = $systemLogger;
        $this->batchSize = max(1, $batchSize);
        $this->timeBudgetSeconds = max(1, $timeBudgetSeconds);
        $this->maxConsecutiveFailures = max(1, $maxConsecutiveFailures);
    }

    /**
     * Payment method of the orders reconciled.
     *
     * @return string
     */
    abstract protected function getPaymentMethod(): string;

    /**
     * Name of the payment method in the logs.
     *
     * @return string
     */
    abstract protected function getLabel(): string;

    /**
     * Code of the flag that keeps the cursor.
     *
     * @return string
     */
    abstract protected function getCursorFlagCode(): string;

    /**
     * Execute the cron.
     *
     * @return void
     */
    public function execute()
    {
        $startedAt = $this->getCurrentTime();

        try {
            [$cursor, $maxId] = $this->getCursor();

            if ($maxId === null) {
                // A new lap: the orders created from now on wait for the next one.
                $maxId = $this->getMaxEntityId();
            }
        } catch (Throwable $exc) {
            $this->logQueryFailure($exc);

            return;
        }

        $run = [
            'batches'     => 0,
            'fetched'     => 0,
            'updated'     => 0,
            'unchanged'   => 0,
            'failed'      => 0,
            'consecutive' => 0,
            'last_id'     => $cursor,
        ];
        $stopReason = null;

        while ($stopReason === null) {
            if ($this->isTimeBudgetOver($startedAt)) {
                $stopReason = self::STOP_TIME_BUDGET_REACHED;
                break;
            }

            try {
                $orderIds = $this->loadBatch($run['last_id'], $maxId);
            } catch (Throwable $exc) {
                $this->logQueryFailure($exc);
                $stopReason = self::STOP_QUERY_FAILED;
                break;
            }

            $run['batches']++;
            $stopReason = $this->processBatch($orderIds, $startedAt, $run);

            if ($stopReason === null && count($orderIds) < $this->batchSize) {
                $stopReason = self::STOP_NO_MORE_ORDERS;
            }
        }

        $lapEnded = $stopReason === self::STOP_NO_MORE_ORDERS;
        $nextCursor = $lapEnded ? 0 : $run['last_id'];
        $this->saveCursor($nextCursor, $lapEnded ? null : $maxId);

        $summary = [
            'cursor'      => $cursor,
            'max_id'      => $maxId,
            'batches'     => $run['batches'],
            'fetched'     => $run['fetched'],
            'updated'     => $run['updated'],
            'unchanged'   => $run['unchanged'],
            'failed'      => $run['failed'],
            'next'        => $nextCursor,
            'stop_reason' => $stopReason,
        ];

        $this->logger->debug(['fetch' => 'Fetch Status '.$this->getLabel().' run'] + $summary);

        if ($run['failed'] > 0 || $stopReason === self::STOP_CONSECUTIVE_FAILURES) {
            // Also with the payment debug off: a general failure must leave a trace.
            $this->systemLogger->warning(
                'Mercado Pago '.$this->getLabel().' status reconciliation: orders not updated',
                $summary
            );
        }
    }

    /**
     * Fetch the orders of one batch, in order, updating the run counters.
     *
     * @param int[] $orderIds
     * @param float $startedAt
     * @param array $run       batches, fetched, updated, unchanged, failed, consecutive and last_id
     *
     * @return string|null the stop reason, or null when the whole batch was fetched
     */
    protected function processBatch(array $orderIds, float $startedAt, array &$run)
    {
        foreach ($orderIds as $orderId) {
            if ($this->isTimeBudgetOver($startedAt)) {
                return self::STOP_TIME_BUDGET_REACHED;
            }

            $run['fetched']++;
            $run['last_id'] = max($run['last_id'], (int) $orderId);

            $this->logger->debug([
                'fetch' => 'Fetch Status '.$this->getLabel().' for Order Id '.$orderId,
            ]);

            $result = $this->fetchOrder((int) $orderId);

            if ($result === FetchStatus::RESULT_UPDATED) {
                $run['updated']++;
            } elseif ($result === FetchStatus::RESULT_UNCHANGED) {
                // Mercado Pago has the same payment the order already has: nothing to update, not a failure.
                $run['unchanged']++;
            } else {
                $run['failed']++;
            }

            $run['consecutive'] = in_array($result, self::FAILURE_RESULTS, true) ? $run['consecutive'] + 1 : 0;

            if ($run['consecutive'] >= $this->maxConsecutiveFailures) {
                return self::STOP_CONSECUTIVE_FAILURES;
            }
        }

        return null;
    }

    /**
     * Reconcile one order. Never throws: one order that fails must not stop the others.
     *
     * @param int $orderId
     *
     * @return string FetchStatus::RESULT_UPDATED, FetchStatus::RESULT_UNCHANGED, a FetchStatus::REASON_* or RESULT_EXCEPTION
     */
    protected function fetchOrder(int $orderId): string
    {
        try {
            return $this->fetchStatus->reconcile($orderId);
        } catch (Throwable $exc) {
            // The message can carry the body of the remote response: only the exception class is logged.
            $this->systemLogger->warning(
                'Mercado Pago '.$this->getLabel().' status reconciliation failed for an order',
                [
                    'order_id'        => $orderId,
                    'reason'          => self::RESULT_EXCEPTION,
                    'exception_class' => get_class($exc),
                ]
            );

            return self::RESULT_EXCEPTION;
        }
    }

    /**
     * Ids of the next orders of the lap: state new, this payment method, after the cursor, up to the lap maximum.
     *
     * @param int $lastId
     * @param int $maxId
     *
     * @return int[]
     */
    protected function loadBatch(int $lastId, int $maxId): array
    {
        $orders = $this->collectionFactory->create()
            ->addFieldToFilter('state', Order::STATE_NEW);

        $select = $orders->getSelect();
        $select->join(
            ['sop' => $orders->getTable('sales_order_payment')],
            'main_table.entity_id = sop.parent_id',
            []
        )
            ->where('sop.method = ?', $this->getPaymentMethod())
            ->where('main_table.entity_id > ?', $lastId)
            ->where('main_table.entity_id <= ?', $maxId)
            ->reset(Select::COLUMNS)
            ->columns(['entity_id' => 'main_table.entity_id'])
            ->order('main_table.entity_id ASC')
            ->limit($this->batchSize);

        return array_map('intval', $orders->getConnection()->fetchCol($select));
    }

    /**
     * Highest entity_id of sales_order, the end of a new lap.
     *
     * @return int
     */
    protected function getMaxEntityId(): int
    {
        $orders = $this->collectionFactory->create();
        $connection = $orders->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()->from($orders->getMainTable(), ['max_id' => 'MAX(entity_id)'])
        );
    }

    /**
     * Cursor saved by the previous run: [last_id, max_id], with max_id null when a new lap starts.
     *
     * @return array
     */
    protected function getCursor(): array
    {
        $data = $this->flagManager->getFlagData($this->getCursorFlagCode());

        if (!is_array($data)) {
            return [0, null];
        }

        $cursor = $this->toPositiveInt($data[self::CURSOR_LAST_ID] ?? null);
        $maxId = $this->toPositiveInt($data[self::CURSOR_MAX_ID] ?? null);

        if ($maxId === 0 || $cursor >= $maxId) {
            return [0, null];
        }

        return [$cursor, $maxId];
    }

    /**
     * Save the cursor for the next run; a failure only logs, the next run starts a new lap.
     *
     * @param int      $cursor
     * @param int|null $maxId
     *
     * @return void
     */
    protected function saveCursor(int $cursor, $maxId)
    {
        try {
            $this->flagManager->saveFlag(
                $this->getCursorFlagCode(),
                [self::CURSOR_LAST_ID => $cursor, self::CURSOR_MAX_ID => $maxId]
            );
        } catch (Throwable $exc) {
            $this->systemLogger->warning(
                'Mercado Pago '.$this->getLabel().' status reconciliation cursor not saved',
                ['exception_class' => get_class($exc)]
            );
        }
    }

    /**
     * Log a failure to read the cursor or to select the orders.
     *
     * @param Throwable $exc
     *
     * @return void
     */
    protected function logQueryFailure(Throwable $exc)
    {
        $this->systemLogger->warning(
            'Mercado Pago '.$this->getLabel().' status reconciliation query failed',
            ['exception_class' => get_class($exc)]
        );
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
     * A non-negative integer from a flag value.
     *
     * @param mixed $value
     *
     * @return int
     */
    protected function toPositiveInt($value): int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : 0;
    }
}
