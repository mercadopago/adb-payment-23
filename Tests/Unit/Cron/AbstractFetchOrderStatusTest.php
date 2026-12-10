<?php

namespace Tests\Unit\Cron;

use Exception;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use MercadoPago\AdbPayment\Cron\AbstractFetchOrderStatus;
use MercadoPago\AdbPayment\Cron\FetchPixOrderStatus;
use MercadoPago\AdbPayment\Model\Console\Command\Notification\FetchStatus;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Batches, cursor and logs of the status reconciliation crons (through the Pix cron).
 */
class AbstractFetchOrderStatusTest extends TestCase
{
    /**
     * Ids of the orders still new with the payment method, as in sales_order.
     *
     * @var int[]
     */
    private $pendingIds = [];

    /**
     * Highest entity_id of sales_order.
     *
     * @var int
     */
    private $maxEntityId = 0;

    /**
     * Flag data saved by the cron.
     *
     * @var mixed
     */
    private $flag;

    /**
     * Result (or Throwable) of FetchStatus::reconcile() per order id; RESULT_UPDATED by default.
     *
     * @var array
     */
    private $results = [];

    /**
     * Order ids reconciled, in order.
     *
     * @var int[]
     */
    private $reconciled = [];

    /**
     * Batches read: [last_id, max_id, limit, method].
     *
     * @var array
     */
    private $batches = [];

    /**
     * @var array
     */
    private $debug = [];

    /**
     * @var array
     */
    private $warnings = [];

    /**
     * Seconds the clock moves on each reading.
     *
     * @var float
     */
    private $tick = 0.0;

    public function testDrainsEveryOrderInBatchesOfTheLimitAndEndsTheLap()
    {
        $this->pendingIds = [3, 7, 8, 12, 15];
        $this->maxEntityId = 20;

        $this->createCron(2)->execute();

        $this->assertSame([3, 7, 8, 12, 15], $this->reconciled);
        $this->assertSame(
            [[0, 20, 2, 'mercadopago_adbpayment_pix'], [7, 20, 2, 'mercadopago_adbpayment_pix'], [12, 20, 2, 'mercadopago_adbpayment_pix']],
            $this->batches
        );
        // The lap ended: the next run starts a new one.
        $this->assertSame(['last_id' => 0, 'max_id' => null], $this->flag);
        $summary = end($this->debug);
        $this->assertSame('Fetch Status Pix run', $summary['fetch']);
        $this->assertSame(3, $summary['batches']);
        $this->assertSame(5, $summary['fetched']);
        $this->assertSame(5, $summary['updated']);
        $this->assertSame(AbstractFetchOrderStatus::STOP_NO_MORE_ORDERS, $summary['stop_reason']);
        // Nothing failed: nothing in the system log.
        $this->assertSame([], $this->warnings);
    }

    public function testStopsAtTheTimeBudgetAndTheNextRunGoesOnFromTheCursor()
    {
        $this->pendingIds = [1, 2, 3, 4, 5];
        $this->maxEntityId = 5;
        // Each clock reading moves 1 s: the budget of 4 s is over after the second order.
        $this->tick = 1.0;

        $this->createCron(100, 4)->execute();

        $this->assertSame([1, 2], $this->reconciled);
        $this->assertSame(['last_id' => 2, 'max_id' => 5], $this->flag);

        // An order created after the lap started waits for the next lap.
        $this->pendingIds[] = 6;
        $this->maxEntityId = 6;
        $this->reconciled = [];
        $this->tick = 0.0;

        $this->createCron(100, 4)->execute();

        $this->assertSame([3, 4, 5], $this->reconciled);
        $this->assertSame(['last_id' => 0, 'max_id' => null], $this->flag);

        $this->reconciled = [];
        $this->createCron(100, 4)->execute();

        // The new lap starts from the beginning: the orders that stayed new are fetched again, 6 included.
        $this->assertSame([1, 2, 3, 4, 5, 6], $this->reconciled);
    }

    public function testLogsAFailedOrderWithoutTheMessageAndGoesOn()
    {
        $this->pendingIds = [1, 2, 3];
        $this->maxEntityId = 3;
        $this->results[2] = new \TypeError('Remote response body {"message":"remote detail"}');

        $this->createCron()->execute();

        $this->assertSame([1, 2, 3], $this->reconciled);
        $this->assertContains(
            [
                'Mercado Pago Pix status reconciliation failed for an order',
                [
                    'order_id'        => 2,
                    'reason'          => AbstractFetchOrderStatus::RESULT_EXCEPTION,
                    'exception_class' => 'TypeError',
                ],
            ],
            $this->warnings
        );
        $summary = end($this->warnings);
        $this->assertSame('Mercado Pago Pix status reconciliation: orders not updated', $summary[0]);
        $this->assertSame(3, $summary[1]['fetched']);
        $this->assertSame(2, $summary[1]['updated']);
        $this->assertSame(1, $summary[1]['failed']);
        // The message can carry the body of the remote response.
        $this->assertStringNotContainsString('remote detail', json_encode([$this->warnings, $this->debug]));
    }

    public function testStopsAfterTooManyFailuresInARowAndKeepsTheCursor()
    {
        $this->pendingIds = [1, 2, 3, 4, 5, 6];
        $this->maxEntityId = 6;
        // Order 1 was not updated for another reason, which does not count as a general failure.
        $this->results[1] = FetchStatus::REASON_NO_NOTIFICATION_ID;
        foreach ([2, 3, 4, 5, 6] as $id) {
            $this->results[$id] = FetchStatus::REASON_UPDATE_FAILED;
        }
        $this->results[3] = new Exception('Read timed out');

        $this->createCron(100, 900, 3)->execute();

        $this->assertSame([1, 2, 3, 4], $this->reconciled);
        $this->assertSame(['last_id' => 4, 'max_id' => 6], $this->flag);
        $summary = end($this->warnings);
        $this->assertSame(AbstractFetchOrderStatus::STOP_CONSECUTIVE_FAILURES, $summary[1]['stop_reason']);
        $this->assertSame(4, $summary[1]['failed']);
    }

    public function testAnUpdatedOrderResetsTheFailuresInARow()
    {
        $this->pendingIds = [1, 2, 3, 4, 5];
        $this->maxEntityId = 5;
        $this->results[1] = FetchStatus::REASON_UPDATE_FAILED;
        $this->results[2] = FetchStatus::REASON_UPDATE_FAILED;
        $this->results[4] = FetchStatus::REASON_UPDATE_FAILED;
        $this->results[5] = FetchStatus::REASON_UPDATE_FAILED;

        $this->createCron(100, 900, 3)->execute();

        $this->assertSame([1, 2, 3, 4, 5], $this->reconciled);
        $this->assertSame(['last_id' => 0, 'max_id' => null], $this->flag);
    }

    /**
     * PSW-5150: an order whose payment did not change on Mercado Pago (a Pix or a boleto pending for days) is
     * counted apart, is not a failure (no warning, no failures in a row) and resets the failures in a row.
     */
    public function testAnUnchangedOrderIsNeitherUpdatedNorAFailure()
    {
        $this->pendingIds = [1, 2, 3, 4, 5];
        $this->maxEntityId = 5;
        $this->results[1] = FetchStatus::RESULT_UNCHANGED;
        $this->results[2] = FetchStatus::RESULT_UNCHANGED;
        $this->results[3] = FetchStatus::RESULT_UNCHANGED;

        $this->createCron(100, 900, 3)->execute();

        $this->assertSame([1, 2, 3, 4, 5], $this->reconciled);
        $summary = end($this->debug);
        $this->assertSame(5, $summary['fetched']);
        $this->assertSame(2, $summary['updated']);
        $this->assertSame(3, $summary['unchanged']);
        $this->assertSame(0, $summary['failed']);
        $this->assertSame(AbstractFetchOrderStatus::STOP_NO_MORE_ORDERS, $summary['stop_reason']);
        $this->assertSame([], $this->warnings);
    }

    public function testAnUnchangedOrderResetsTheFailuresInARow()
    {
        $this->pendingIds = [1, 2, 3, 4, 5];
        $this->maxEntityId = 5;
        $this->results[1] = FetchStatus::REASON_UPDATE_FAILED;
        $this->results[2] = FetchStatus::REASON_UPDATE_FAILED;
        $this->results[3] = FetchStatus::RESULT_UNCHANGED;
        $this->results[4] = FetchStatus::REASON_UPDATE_FAILED;
        $this->results[5] = FetchStatus::REASON_UPDATE_FAILED;

        $this->createCron(100, 900, 3)->execute();

        $this->assertSame([1, 2, 3, 4, 5], $this->reconciled);
        $summary = end($this->warnings);
        $this->assertSame(AbstractFetchOrderStatus::STOP_NO_MORE_ORDERS, $summary[1]['stop_reason']);
        $this->assertSame(4, $summary[1]['failed']);
        $this->assertSame(1, $summary[1]['unchanged']);
    }

    /**
     * Review #48 (skhalil_meli): notifications Mercado Pago does not know (HTTP 404, e.g. old sandbox orders) fail
     * one order each and do not stop the run like invalid credentials or Mercado Pago down.
     */
    public function testNotificationsMercadoPagoDoesNotKnowDoNotStopTheRun()
    {
        $this->pendingIds = range(1, 12);
        $this->maxEntityId = 12;
        foreach (range(1, 11) as $id) {
            $this->results[$id] = FetchStatus::REASON_NOT_FOUND;
        }

        $this->createCron(100, 900, 3)->execute();

        $this->assertSame(range(1, 12), $this->reconciled);
        $this->assertSame(['last_id' => 0, 'max_id' => null], $this->flag);
        $summary = end($this->warnings);
        $this->assertSame(AbstractFetchOrderStatus::STOP_NO_MORE_ORDERS, $summary[1]['stop_reason']);
        $this->assertSame(11, $summary[1]['failed']);
        $this->assertSame(1, $summary[1]['updated']);
    }

    /**
     * @dataProvider invalidCursorProvider
     *
     * @param mixed $flag
     */
    public function testAnInvalidCursorStartsANewLap($flag)
    {
        $this->pendingIds = [1, 2];
        $this->maxEntityId = 2;
        $this->flag = $flag;

        $this->createCron()->execute();

        $this->assertSame([1, 2], $this->reconciled);
        $this->assertSame([0, 2, 100, 'mercadopago_adbpayment_pix'], $this->batches[0]);
    }

    /**
     * @return array
     */
    public function invalidCursorProvider()
    {
        return [
            'no flag'               => [null],
            'not an array'          => ['7'],
            'cursor past the lap'   => [['last_id' => 9, 'max_id' => 5]],
            'no maximum'            => [['last_id' => 1, 'max_id' => null]],
            'negative values'       => [['last_id' => -1, 'max_id' => -5]],
        ];
    }

    public function testLogsAFailedSelectionAndFetchesNothing()
    {
        $flagManager = $this->createMock(FlagManager::class);
        $flagManager->method('getFlagData')->willThrowException(new Exception('SQLSTATE[HY000] secret detail'));
        $flagManager->expects($this->never())->method('saveFlag');

        $this->createCron(100, 900, 10, $flagManager)->execute();

        $this->assertSame([], $this->reconciled);
        $this->assertSame(
            [['Mercado Pago Pix status reconciliation query failed', ['exception_class' => Exception::class]]],
            $this->warnings
        );
    }

    public function testAFailedBatchSelectionKeepsTheCursor()
    {
        $this->pendingIds = [1, 2, 3];
        $this->maxEntityId = 3;
        $this->flag = ['last_id' => 1, 'max_id' => 3];

        $this->createCron(100, 900, 10, null, true)->execute();

        $this->assertSame([], $this->reconciled);
        $this->assertSame(['last_id' => 1, 'max_id' => 3], $this->flag);
        $this->assertSame('Mercado Pago Pix status reconciliation query failed', $this->warnings[0][0]);
    }

    public function testLogsACursorThatWasNotSaved()
    {
        $flagManager = $this->createMock(FlagManager::class);
        $flagManager->method('getFlagData')->willReturn(null);
        $flagManager->method('saveFlag')->willThrowException(new Exception('Deadlock'));
        $this->pendingIds = [1];
        $this->maxEntityId = 1;

        $this->createCron(100, 900, 10, $flagManager)->execute();

        $this->assertSame([1], $this->reconciled);
        $this->assertSame(
            [['Mercado Pago Pix status reconciliation cursor not saved', ['exception_class' => Exception::class]]],
            $this->warnings
        );
    }

    /**
     * The cron of the test: the Pix one, with a clock that moves $this->tick on each reading.
     *
     * @param int              $batchSize
     * @param int              $timeBudget
     * @param int              $maxFailures
     * @param FlagManager|null $flagManager
     * @param bool             $failBatch
     *
     * @return FetchPixOrderStatus
     */
    private function createCron(
        $batchSize = 100,
        $timeBudget = 900,
        $maxFailures = 10,
        $flagManager = null,
        $failBatch = false
    ) {
        $test = $this;
        $query = [];

        $select = $this->createMock(Select::class);
        $select->method('join')->willReturnSelf();
        $select->method('reset')->willReturnSelf();
        $select->method('columns')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(function ($condition, $value) use ($select, &$query) {
            $query[$condition] = $value;

            return $select;
        });
        $select->method('limit')->willReturnCallback(function ($limit) use ($select, &$query) {
            $query['limit'] = $limit;

            return $select;
        });

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturnCallback(function () use ($test) {
            return (string) $test->maxEntityId;
        });
        $connection->method('fetchCol')->willReturnCallback(function () use ($test, &$query, $failBatch) {
            if ($failBatch) {
                throw new Exception('SQLSTATE[HY000] secret detail');
            }
            $test->batches[] = [
                $query['main_table.entity_id > ?'],
                $query['main_table.entity_id <= ?'],
                $query['limit'],
                $query['sop.method = ?'],
            ];
            $ids = array_values(array_filter($test->pendingIds, function ($id) use ($query) {
                return $id > $query['main_table.entity_id > ?'] && $id <= $query['main_table.entity_id <= ?'];
            }));

            return array_map('strval', array_slice($ids, 0, $query['limit']));
        });

        $collection = $this->createMock(Collection::class);
        $collection->method('addFieldToFilter')->with('state', Order::STATE_NEW)->willReturnSelf();
        $collection->method('getSelect')->willReturn($select);
        $collection->method('getTable')->with('sales_order_payment')->willReturn('prefix_sales_order_payment');
        $collection->method('getMainTable')->willReturn('prefix_sales_order');
        $collection->method('getConnection')->willReturn($connection);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        if (!$flagManager) {
            $flagManager = $this->createMock(FlagManager::class);
            $flagManager->method('getFlagData')
                ->with(FetchPixOrderStatus::CURSOR_FLAG_CODE)
                ->willReturnCallback(function () use ($test) {
                    return $test->flag;
                });
            $flagManager->method('saveFlag')
                ->willReturnCallback(function ($code, $data) use ($test) {
                    $test->assertSame(FetchPixOrderStatus::CURSOR_FLAG_CODE, $code);
                    $test->flag = $data;

                    return true;
                });
        }

        $fetchStatus = $this->createMock(FetchStatus::class);
        $fetchStatus->method('reconcile')->willReturnCallback(function ($orderId) use ($test) {
            $test->assertIsInt($orderId);
            $test->reconciled[] = $orderId;
            $result = $test->results[$orderId] ?? FetchStatus::RESULT_UPDATED;
            if ($result instanceof \Throwable) {
                throw $result;
            }

            return $result;
        });
        $fetchStatus->expects($this->never())->method('fetch');

        $logger = $this->createMock(Logger::class);
        $logger->method('debug')->willReturnCallback(function (array $data) use ($test) {
            $test->debug[] = $data;
        });

        $systemLogger = $this->createMock(LoggerInterface::class);
        $systemLogger->method('warning')->willReturnCallback(function ($message, array $context) use ($test) {
            $test->warnings[] = [$message, $context];
        });

        return new class(
            $logger,
            $fetchStatus,
            $collectionFactory,
            $flagManager,
            $systemLogger,
            $batchSize,
            $timeBudget,
            $maxFailures,
            $this
        ) extends FetchPixOrderStatus {
            /**
             * @var AbstractFetchOrderStatusTest
             */
            private $test;

            /**
             * @var float
             */
            private $now = 1000.0;

            public function __construct(
                $logger,
                $fetchStatus,
                $collectionFactory,
                $flagManager,
                $systemLogger,
                $batchSize,
                $timeBudget,
                $maxFailures,
                $test
            ) {
                parent::__construct(
                    $logger,
                    $fetchStatus,
                    $collectionFactory,
                    $flagManager,
                    $systemLogger,
                    $batchSize,
                    $timeBudget,
                    $maxFailures
                );
                $this->test = $test;
            }

            protected function getCurrentTime(): float
            {
                $now = $this->now;
                $this->now += $this->test->getTick();

                return $now;
            }
        };
    }

    /**
     * Seconds the clock of the cron moves on each reading.
     *
     * @return float
     */
    public function getTick()
    {
        return $this->tick;
    }
}
