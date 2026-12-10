<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Cron;

use ArrayIterator;
use Exception;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use MercadoPago\AdbPayment\Cron\CancelCheckoutPro;
use MercadoPago\AdbPayment\Gateway\Config\ConfigCheckoutPro;
use MercadoPago\AdbPayment\Model\MPApi\PreferenceExpiration;
use MercadoPago\AdbPayment\Model\Order\CancellationVerifier;
use MercadoPago\AdbPayment\Observer\OrderCancelAfterObserver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CancelCheckoutProTest extends TestCase
{
    private const EXPIRATION = '2026-12-01 23:59:59';

    private const CREATED_AT = '2026-11-20 10:00:00';

    private const HEADERS = ['Authorization' => 'Bearer TOKEN'];

    /**
     * Payment data of an order nobody changed while Mercado Pago was queried.
     */
    private const PAYMENT_DATA = [
        'status'                 => 'pending',
        'last_trans_id'          => 'pref',
        'additional_information' => ['method_title' => 'Checkout Pro', 'mp_is_test' => true],
        'additional_data'        => null,
    ];

    /**
     * @var Logger|MockObject
     */
    private $loggerMock;

    /**
     * @var ConfigCheckoutPro|MockObject
     */
    private $configCheckoutProMock;

    /**
     * @var Select|MockObject
     */
    private $selectMock;

    /**
     * @var Collection|MockObject
     */
    private $collectionMock;

    /**
     * @var CollectionFactory|MockObject
     */
    private $collectionFactoryMock;

    /**
     * @var CancellationVerifier|MockObject
     */
    private $verifierMock;

    /**
     * @var OrderFactory|MockObject
     */
    private $orderFactoryMock;

    /**
     * @var OrderResource|MockObject
     */
    private $orderResourceMock;

    /**
     * @var Select|MockObject
     */
    private $lockSelectMock;

    /**
     * @var FlagManager|MockObject
     */
    private $flagManagerMock;

    /**
     * @var PreferenceExpiration|MockObject
     */
    private $preferenceExpirationMock;

    /**
     * System log entries (PSR logger): [level, message, context].
     *
     * @var array
     */
    private $systemLogged = [];

    /**
     * @var LoggerInterface|MockObject
     */
    private $systemLoggerMock;

    /**
     * Highest entity_id of sales_order; null is the highest key of $database.
     *
     * @var int|null
     */
    private $maxEntityId;

    /**
     * Preferences expired on Mercado Pago, in order.
     *
     * @var array
     */
    private $expiredPreferences = [];

    /**
     * Highest entity_id read at the start of each lap, in order.
     *
     * @var array
     */
    private $lapStarts = [];

    /**
     * Cursor kept in the flag table.
     *
     * @var mixed
     */
    private $flagData;

    /**
     * Cursors saved by the cron, in order.
     *
     * @var array
     */
    private $savedCursors = [];

    /**
     * Transaction calls on the order resource, in order.
     *
     * @var array
     */
    private $transactions = [];

    /**
     * Checkout Pro orders that match the selection, by entity id.
     *
     * @var array
     */
    private $database = [];

    /**
     * Cursor and limit of the last selection.
     *
     * @var array
     */
    private $query = [];

    /**
     * Cursor of each selection, in order.
     *
     * @var array
     */
    private $queriedCursors = [];

    /**
     * Number of the selection (1 = first) that fails when loaded; 0 never fails.
     *
     * @var int
     */
    private $failingQuery = 0;

    /**
     * Seconds returned by the clock of the cron.
     *
     * @var float
     */
    private $now = 0.0;

    /**
     * Orders returned by the order factory, by entity id.
     *
     * @var array
     */
    private $reloaded = [];

    /**
     * @var array
     */
    private $logged = [];

    /**
     * @var CancelCheckoutPro
     */
    private $cron;

    protected function setUp(): void
    {
        $this->logged = [];
        $this->reloaded = [];
        $this->flagData = null;
        $this->savedCursors = [];
        $this->transactions = [];
        $this->database = [];
        $this->query = [];
        $this->queriedCursors = [];
        $this->failingQuery = 0;
        $this->now = 0.0;
        $this->maxEntityId = null;
        $this->expiredPreferences = [];
        $this->lapStarts = [];
        $this->systemLogged = [];

        $this->systemLoggerMock = $this->createMock(LoggerInterface::class);
        $this->systemLoggerMock->method('warning')->willReturnCallback(function ($message, $context = []) {
            $this->systemLogged[] = ['warning', $message, $context];
        });

        $this->loggerMock = $this->createMock(Logger::class);
        $this->loggerMock->method('debug')->willReturnCallback(function ($data) {
            $this->logged[] = $data;
        });

        $this->configCheckoutProMock = $this->createMock(ConfigCheckoutPro::class);
        $this->configCheckoutProMock->method('getExpiredPaymentDate')->willReturn(self::EXPIRATION);

        $this->selectMock = $this->createMock(Select::class);
        $this->selectMock->method('join')->willReturnSelf();
        $this->selectMock->method('where')->willReturnCallback(function ($condition, $value = null) {
            if ($condition === 'main_table.entity_id > ?') {
                $this->query['cursor'] = $value;
                $this->queriedCursors[] = $value;
            }

            if ($condition === 'main_table.entity_id <= ?') {
                $this->query['max'] = $value;
            }

            return $this->selectMock;
        });

        $this->collectionMock = $this->createMock(Collection::class);
        $this->collectionMock->method('addFieldToFilter')->willReturnSelf();
        $this->collectionMock->method('addAttributeToFilter')->willReturnSelf();
        $this->collectionMock->method('setOrder')->willReturnSelf();
        $this->collectionMock->method('setPageSize')->willReturnCallback(function ($limit) {
            $this->query['limit'] = $limit;

            return $this->collectionMock;
        });
        $this->collectionMock->method('setCurPage')->willReturnSelf();
        $this->collectionMock->method('getSelect')->willReturn($this->selectMock);
        $this->collectionMock->method('getIterator')->willReturnCallback(function () {
            if ($this->failingQuery === count($this->queriedCursors)) {
                throw new Exception('database gone');
            }

            return new ArrayIterator($this->selectedOrders());
        });

        $this->collectionFactoryMock = $this->getMockBuilder(CollectionFactory::class)
            ->disableOriginalConstructor()
            ->setMethods(['create'])
            ->getMock();
        $this->collectionFactoryMock->method('create')->willReturnCallback(function () {
            $this->query = [];

            return $this->collectionMock;
        });

        $this->lockSelectMock = $this->createMock(Select::class);
        $this->lockSelectMock->method('from')->willReturnSelf();
        $this->lockSelectMock->method('join')->willReturnSelf();
        $this->lockSelectMock->method('where')->willReturnSelf();
        $this->lockSelectMock->method('forUpdate')->willReturnSelf();

        // The highest entity_id at the start of a lap, read with its own select.
        $maxSelectMock = $this->createMock(Select::class);
        $maxSelectMock->method('from')->willReturnSelf();

        $connectionMock = $this->createMock(AdapterInterface::class);
        $connectionMock->method('select')->willReturnCallback(function () use ($maxSelectMock) {
            // The row lock is the first select of the transaction.
            return end($this->transactions) === 'beginTransaction' ? $this->lockSelectMock : $maxSelectMock;
        });
        $connectionMock->method('fetchOne')->willReturnCallback(function ($select) {
            if ($select !== $this->lockSelectMock) {
                $this->lapStarts[] = $this->currentMaxEntityId();

                return (string) $this->currentMaxEntityId();
            }

            $this->transactions[] = 'lock';

            return '1';
        });

        $this->orderResourceMock = $this->createMock(OrderResource::class);
        $this->orderResourceMock->method('getConnection')->willReturn($connectionMock);
        $this->orderResourceMock->method('getMainTable')->willReturn('sales_order');
        $this->orderResourceMock->method('getTable')->willReturnArgument(0);
        foreach (['beginTransaction', 'commit', 'rollBack'] as $call) {
            $this->orderResourceMock->method($call)->willReturnCallback(function () use ($call) {
                $this->transactions[] = $call;

                return $this->orderResourceMock;
            });
        }

        $this->flagManagerMock = $this->createMock(FlagManager::class);
        $this->flagManagerMock->method('getFlagData')->with(CancelCheckoutPro::CURSOR_FLAG_CODE)
            ->willReturnCallback(function () {
                return $this->flagData;
            });
        $this->flagManagerMock->method('saveFlag')->willReturnCallback(function ($code, $value) {
            $this->assertSame(CancelCheckoutPro::CURSOR_FLAG_CODE, $code);
            $this->savedCursors[] = $value;
            $this->flagData = $value;

            return true;
        });

        $this->verifierMock = $this->createMock(CancellationVerifier::class);
        $this->verifierMock->method('getQueryHeaders')->willReturn(self::HEADERS);

        $this->preferenceExpirationMock = $this->createMock(PreferenceExpiration::class);
        $this->preferenceExpirationMock->method('expire')
            ->willReturnCallback(function ($preferenceId, $headers, $clientConfigs = null) {
                // The credential of the order's environment, and the limits of the payment queries (null).
                $this->assertSame(self::HEADERS, $headers);
                $this->assertNull($clientConfigs);
                $this->transactions[] = 'expire';
                $this->expiredPreferences[] = $preferenceId;
            });

        $this->orderFactoryMock = $this->getMockBuilder(OrderFactory::class)
            ->disableOriginalConstructor()
            ->setMethods(['create'])
            ->getMock();
        $this->orderFactoryMock->method('create')->willReturnCallback(function () {
            $loader = $this->getMockBuilder(\stdClass::class)->addMethods(['load'])->getMock();
            $loader->method('load')->willReturnCallback(function ($orderId) {
                $this->transactions[] = 'load';

                return $this->reloaded[$orderId];
            });

            return $loader;
        });

        $this->cron = $this->createCron();
    }

    /**
     * Cron with the given limits (batch size, time budget, failures in a row); with $clock, the clock is
     * $this->now, so the tests move the time without waiting.
     */
    private function createCron(?int $batchSize = null, array $limits = [], bool $clock = false): CancelCheckoutPro
    {
        $arguments = [
            $this->loggerMock,
            $this->configCheckoutProMock,
            $this->collectionFactoryMock,
            $this->verifierMock,
            $this->orderFactoryMock,
            $this->orderResourceMock,
            $this->flagManagerMock,
            $this->preferenceExpirationMock,
            $this->systemLoggerMock,
        ];

        if ($batchSize !== null || $limits) {
            $arguments[] = $batchSize !== null ? $batchSize : CancelCheckoutPro::BATCH_SIZE;
        }

        foreach ($limits as $limit) {
            $arguments[] = $limit;
        }

        if (!$clock) {
            return new CancelCheckoutPro(...$arguments);
        }

        $cron = $this->getMockBuilder(CancelCheckoutPro::class)
            ->setConstructorArgs($arguments)
            ->onlyMethods(['getCurrentTime'])
            ->getMock();
        $cron->method('getCurrentTime')->willReturnCallback(function () {
            return $this->now;
        });

        return $cron;
    }

    /**
     * Orders of the database after the cursor and up to the end of the lap, by ascending entity id,
     * limited to the page size.
     *
     * @return array
     */
    private function selectedOrders(): array
    {
        $cursor = isset($this->query['cursor']) ? $this->query['cursor'] : 0;
        $max = isset($this->query['max']) ? $this->query['max'] : PHP_INT_MAX;
        $limit = isset($this->query['limit']) ? $this->query['limit'] : PHP_INT_MAX;
        ksort($this->database);

        $selected = array_filter($this->database, function ($entityId) use ($cursor, $max) {
            return $entityId > $cursor && $entityId <= $max;
        }, ARRAY_FILTER_USE_KEY);

        return array_values(array_slice($selected, 0, $limit, true));
    }

    private function currentMaxEntityId(): int
    {
        if ($this->maxEntityId !== null) {
            return $this->maxEntityId;
        }

        return empty($this->database) ? 0 : max(array_keys($this->database));
    }

    /**
     * Order payment with the data compared under the lock.
     *
     * @return MockObject
     */
    private function orderPayment(array $data, array $methods = [])
    {
        $payment = $this->getMockBuilder(\stdClass::class)
            ->addMethods(array_merge(
                ['getMethod', 'getLastTransId', 'getAdditionalInformation', 'getAdditionalData'],
                $methods
            ))
            ->getMock();
        $payment->method('getMethod')->willReturn(isset($data['method']) ? $data['method'] : ConfigCheckoutPro::METHOD);
        $payment->method('getLastTransId')->willReturn($data['last_trans_id']);
        $payment->method('getAdditionalInformation')->willReturn($data['additional_information']);
        $payment->method('getAdditionalData')->willReturn($data['additional_data']);

        return $payment;
    }

    /**
     * Order as listed by the collection: never changed by the cron.
     *
     * @return Order|MockObject
     */
    private function listedOrder(int $entityId, string $preferenceId = 'pref')
    {
        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn($entityId);
        $order->method('getExtOrderId')->willReturn($preferenceId);
        $order->method('getStatus')->willReturn(self::PAYMENT_DATA['status']);
        $order->method('getPayment')->willReturn($this->orderPayment(self::PAYMENT_DATA));
        $order->expects($this->never())->method('cancel');
        $order->expects($this->never())->method('save');

        return $order;
    }

    /**
     * Order data kept by the mock (getData/setData), as the cron and the observer use it.
     */
    private function withOrderData($order, array $data = []): void
    {
        $order->method('setData')->willReturnCallback(function ($key, $value) use (&$data, $order) {
            $data[$key] = $value;

            return $order;
        });
        $order->method('getData')->willReturnCallback(function ($key) use (&$data) {
            return isset($data[$key]) ? $data[$key] : null;
        });
    }

    /**
     * Order read again from the database before writing.
     *
     * @return Order|MockObject
     */
    private function reloadedOrder(
        int $entityId,
        bool $expectCancel,
        array $overrides = []
    ) {
        $data = array_merge(
            [
                'entity_id'   => $entityId,
                'state'       => Order::STATE_NEW,
                'method'      => ConfigCheckoutPro::METHOD,
                'pref'        => 'pref',
                'created_at'  => self::CREATED_AT,
                'has_payment' => true,
                // The checkout created the order with its preference transaction (order_cancel_after expires it).
                'preference_transaction' => 'pref',
                // Order::canCancel(), and whether Order::cancel() moves the order to canceled.
                'can_cancel'             => true,
                'cancel_reaches_state'   => true,
            ],
            self::PAYMENT_DATA,
            $overrides
        );

        $payment = $this->orderPayment($data, [
            'setPreparedMessage',
            'registerVoidNotification',
            'setIsTransactionApproved',
            'setIsTransactionDenied',
            'setIsTransactionPending',
            'setIsInProcess',
            'setIsTransactionClosed',
            'setShouldCloseParentTransaction',
            'setAmountCanceled',
            'setBaseAmountCanceled',
        ]);

        $state = $data['state'];
        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn($data['entity_id']);
        $order->method('getState')->willReturnCallback(function () use (&$state) {
            return $state;
        });
        $order->method('canCancel')->willReturn($data['can_cancel']);
        $order->method('getStatus')->willReturn($data['status']);
        $order->method('getExtOrderId')->willReturn($data['pref']);
        $order->method('getCreatedAt')->willReturn($data['created_at']);
        $order->method('getTotalDue')->willReturn(100.0);
        $order->method('getBaseTotalDue')->willReturn(50.0);
        $order->method('getPayment')->willReturn($data['has_payment'] ? $payment : null);
        $this->withOrderData($order);

        if ($expectCancel) {
            $payment->expects($this->once())->method('registerVoidNotification')->with(100.0);
            $payment->expects($this->once())->method('setIsTransactionDenied')->with(true);
            $payment->expects($this->once())->method('setAmountCanceled')->with(100.0);
            $payment->expects($this->once())->method('setBaseAmountCanceled')->with(50.0);
            $order->expects($this->once())->method('cancel')->willReturnCallback(
                function () use ($order, $data, &$state) {
                    $this->transactions[] = 'cancel';

                    if (!$data['cancel_reaches_state']) {
                        // Magento refused the transition without an error: no order_cancel_after.
                        return $order;
                    }

                    // What OrderCancelAfterObserver does with the order_cancel_after event.
                    $this->assertTrue($order->getData(OrderCancelAfterObserver::DEFER_PREFERENCE_EXPIRATION));
                    $state = Order::STATE_CANCELED;

                    if ($data['preference_transaction'] !== null) {
                        $order->setData(OrderCancelAfterObserver::PREFERENCE_TO_EXPIRE, $data['preference_transaction']);
                    }

                    return $order;
                }
            );
            $order->expects($data['cancel_reaches_state'] ? $this->once() : $this->never())->method('save')
                ->willReturnCallback(function () use ($order, $data) {
                if (isset($data['save_error'])) {
                    throw $data['save_error'];
                }

                return $order;
            });
        } else {
            $payment->expects($this->never())->method('registerVoidNotification');
            $order->expects($this->never())->method('cancel');
            $order->expects($this->never())->method('save');
        }

        $this->reloaded[$entityId] = $order;

        return $order;
    }

    private function withOrders(array $orders): void
    {
        foreach ($orders as $order) {
            $this->database[$order->getEntityId()] = $order;
        }
    }

    private function evaluatedIds(): array
    {
        $ids = [];
        foreach ($this->logged as $entry) {
            if (isset($entry['fetch']) && $entry['fetch'] === 'Checkout Pro cancellation evaluation') {
                $ids[] = $entry['order_id'];
            }
        }

        return $ids;
    }

    /**
     * Cursors saved by the cron: the last order evaluated of each save.
     */
    private function savedLastIds(): array
    {
        return array_map(function ($saved) {
            return $saved[CancelCheckoutPro::CURSOR_LAST_ID];
        }, $this->savedCursors);
    }

    private function lastRunLog(): array
    {
        $runs = array_values(array_filter($this->logged, function ($entry) {
            return isset($entry['fetch']) && $entry['fetch'] === 'Checkout Pro cancellation run';
        }));

        return $runs[count($runs) - 1];
    }

    private function decision(bool $allowed, string $message): array
    {
        return [
            'allowed' => $allowed,
            'value'   => $allowed ? CancellationVerifier::VALUE_ALLOWED : CancellationVerifier::VALUE_PRESERVED,
            'message' => $message,
        ];
    }

    private function loggedFor(int $orderId): array
    {
        return array_values(array_filter($this->logged, function ($entry) use ($orderId) {
            return isset($entry['order_id']) && $entry['order_id'] === $orderId;
        }));
    }

    private function lastLogFor(int $orderId): array
    {
        $logs = $this->loggedFor($orderId);

        return $logs[count($logs) - 1];
    }

    public function testExecuteSelectsExpiredCheckoutProOrdersAfterTheCursorByEntityId(): void
    {
        $this->flagData = [CancelCheckoutPro::CURSOR_LAST_ID => 7, CancelCheckoutPro::CURSOR_MAX_ID => 40];

        $selectMock = $this->createMock(Select::class);
        $selectMock->expects($this->once())->method('join')->willReturnSelf();
        $selectMock->expects($this->exactly(3))->method('where')
            ->withConsecutive(
                ['sop.method = ?', ConfigCheckoutPro::METHOD],
                ['main_table.entity_id > ?', 7],
                ['main_table.entity_id <= ?', 40]
            )
            ->willReturnSelf();

        $collectionMock = $this->createMock(Collection::class);
        $collectionMock->expects($this->once())->method('addFieldToFilter')
            ->with('state', Order::STATE_NEW)->willReturnSelf();
        $collectionMock->expects($this->once())->method('addAttributeToFilter')
            ->with('created_at', ['lteq' => self::EXPIRATION])->willReturnSelf();
        $collectionMock->expects($this->once())->method('setOrder')
            ->with('main_table.entity_id', 'ASC')->willReturnSelf();
        $collectionMock->expects($this->once())->method('setPageSize')
            ->with(CancelCheckoutPro::BATCH_SIZE)->willReturnSelf();
        $collectionMock->expects($this->once())->method('setCurPage')->with(1)->willReturnSelf();
        $collectionMock->method('getSelect')->willReturn($selectMock);
        $collectionMock->method('getIterator')->willReturn(new ArrayIterator([]));

        $this->collectionFactoryMock = $this->getMockBuilder(CollectionFactory::class)
            ->disableOriginalConstructor()
            ->setMethods(['create'])
            ->getMock();
        $this->collectionFactoryMock->method('create')->willReturn($collectionMock);

        $this->verifierMock->expects($this->never())->method('verify');

        $this->createCron()->execute();

        // The lap went on: the highest entity_id was not read again, and the lap ended.
        $this->assertSame([], $this->lapStarts);
        $this->assertSame(
            [[CancelCheckoutPro::CURSOR_LAST_ID => 0, CancelCheckoutPro::CURSOR_MAX_ID => null]],
            $this->savedCursors
        );
    }

    public function testFullBatchIsFollowedByTheNextBatchInTheSameRun(): void
    {
        $this->withOrders([$this->listedOrder(5), $this->listedOrder(6), $this->listedOrder(9)]);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(false, CancellationVerifier::MESSAGE_APPROVED_PAYMENT_FOUND));

        $this->createCron(3)->execute();

        $this->assertSame([0, 9], $this->queriedCursors);
        $this->assertSame([0], $this->savedLastIds());
        $this->assertSame(
            [
                'fetch'       => 'Checkout Pro cancellation run',
                'cursor'      => 0,
                'max_id'      => 9,
                'batches'     => 2,
                'evaluated'   => 3,
                'canceled'    => 0,
                'next'        => 0,
                'stop_reason' => CancelCheckoutPro::STOP_NO_MORE_ORDERS,
            ],
            $this->lastRunLog()
        );
    }

    public function testDrainsSuccessiveBatchesInOneRunAndResetsTheCursorAtTheEnd(): void
    {
        $this->flagData = 2;
        foreach (range(1, 10) as $entityId) {
            $this->withOrders([$this->listedOrder($entityId)]);
        }
        $this->reloadedOrder(4, true);
        $this->reloadedOrder(9, true);
        $this->verifierMock->method('verify')->willReturnCallback(function ($order) {
            return in_array($order->getEntityId(), [4, 9], true)
                ? $this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT)
                : $this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN);
        });

        $this->createCron(3)->execute();

        $this->assertSame([3, 4, 5, 6, 7, 8, 9, 10], $this->evaluatedIds());
        $this->assertSame([2, 5, 8], $this->queriedCursors);
        $this->assertSame([0], $this->savedLastIds());
        $this->assertSame(
            [
                'fetch'       => 'Checkout Pro cancellation run',
                'cursor'      => 2,
                'max_id'      => 10,
                'batches'     => 3,
                'evaluated'   => 8,
                'canceled'    => 2,
                'next'        => 0,
                'stop_reason' => CancelCheckoutPro::STOP_NO_MORE_ORDERS,
            ],
            $this->lastRunLog()
        );
    }

    public function testStopsAtTheTimeBudgetAndTheNextRunGoesOnFromTheCursor(): void
    {
        foreach (range(1, 20) as $entityId) {
            $this->withOrders([$this->listedOrder($entityId)]);
        }
        $this->verifierMock->method('verify')->willReturnCallback(function () {
            $this->now += 100;

            return $this->decision(false, CancellationVerifier::MESSAGE_APPROVED_PAYMENT_FOUND);
        });
        $cron = $this->createCron(5, [], true);

        $cron->execute();

        // Order 10 would start 900 s after the run started (the default budget): it is left for the next run.
        $this->assertSame(range(1, 9), $this->evaluatedIds());
        $this->assertSame([0, 5], $this->queriedCursors);
        $this->assertSame([9], $this->savedLastIds());
        $this->assertSame(CancelCheckoutPro::STOP_TIME_BUDGET_REACHED, $this->lastRunLog()['stop_reason']);
        $this->assertSame(2, $this->lastRunLog()['batches']);
        $this->assertSame(9, $this->lastRunLog()['next']);

        $this->now = 50000.0;
        $cron->execute();

        $this->assertSame(9, $this->queriedCursors[2]);
        $this->assertSame(range(1, 18), $this->evaluatedIds());
        $this->assertSame([9, 18], $this->savedLastIds());
    }

    public function testNoBatchIsSelectedAfterTheTimeBudget(): void
    {
        foreach (range(1, 6) as $entityId) {
            $this->withOrders([$this->listedOrder($entityId)]);
        }
        $this->verifierMock->method('verify')->willReturnCallback(function () {
            $this->now += 20;

            return $this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN);
        });

        $this->createCron(3, [60], true)->execute();

        $this->assertSame([1, 2, 3], $this->evaluatedIds());
        $this->assertSame([0], $this->queriedCursors);
        $this->assertSame([3], $this->savedLastIds());
        $this->assertSame(CancelCheckoutPro::STOP_TIME_BUDGET_REACHED, $this->lastRunLog()['stop_reason']);
    }

    public function testStopsAfterTenLookupFailuresInARow(): void
    {
        foreach (range(1, 15) as $entityId) {
            $this->withOrders([$this->listedOrder($entityId)]);
        }
        $this->verifierMock->expects($this->exactly(10))->method('verify')->willReturnCallback(function ($order) {
            return $this->decision(false, $order->getEntityId() % 2
                ? CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_FAILED
                : CancellationVerifier::MESSAGE_PAYMENT_LOOKUP_FAILED);
        });

        $this->createCron(4)->execute();

        $this->assertSame(range(1, 10), $this->evaluatedIds());
        $this->assertSame([0, 4, 8], $this->queriedCursors);
        $this->assertSame([10], $this->savedLastIds());
        $this->assertSame(
            [
                'fetch'       => 'Checkout Pro cancellation run',
                'cursor'      => 0,
                'max_id'      => 15,
                'batches'     => 3,
                'evaluated'   => 10,
                'canceled'    => 0,
                'next'        => 10,
                'stop_reason' => CancelCheckoutPro::STOP_CONSECUTIVE_LOOKUP_FAILURES,
            ],
            $this->lastRunLog()
        );
    }

    public function testALookupThatDoesNotFailResetsTheFailureCount(): void
    {
        foreach (range(1, 25) as $entityId) {
            $this->withOrders([$this->listedOrder($entityId)]);
        }
        // 9 failures, one order read (approved payment), then 10 failures: the run stops at order 20.
        $this->verifierMock->method('verify')->willReturnCallback(function ($order) {
            return $order->getEntityId() === 10
                ? $this->decision(false, CancellationVerifier::MESSAGE_APPROVED_PAYMENT_FOUND)
                : $this->decision(false, CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_FAILED);
        });

        $this->createCron()->execute();

        $this->assertSame(range(1, 20), $this->evaluatedIds());
        $this->assertSame([20], $this->savedLastIds());
        $this->assertSame(CancelCheckoutPro::STOP_CONSECUTIVE_LOOKUP_FAILURES, $this->lastRunLog()['stop_reason']);
    }

    public function testFailureLimitIsConfigurable(): void
    {
        foreach (range(1, 5) as $entityId) {
            $this->withOrders([$this->listedOrder($entityId)]);
        }
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_LOOKUP_FAILED));

        $this->createCron(2, [CancelCheckoutPro::TIME_BUDGET_SECONDS, 3])->execute();

        $this->assertSame([1, 2, 3], $this->evaluatedIds());
        $this->assertSame([3], $this->savedLastIds());
    }

    public function testSelectionFailureOnALaterBatchKeepsTheCursorWhereTheRunStopped(): void
    {
        foreach (range(1, 5) as $entityId) {
            $this->withOrders([$this->listedOrder($entityId)]);
        }
        $this->failingQuery = 2;
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN));

        $this->createCron(2)->execute();

        $this->assertSame([1, 2], $this->evaluatedIds());
        $this->assertContains(['fetch' => 'Cancel Checkout Pro query failed', 'error' => Exception::class], $this->logged);
        $this->assertSame([2], $this->savedLastIds());
        $this->assertSame(CancelCheckoutPro::STOP_QUERY_FAILED, $this->lastRunLog()['stop_reason']);
        $this->assertSame(1, $this->lastRunLog()['batches']);
    }

    public function testInvalidLimitsBecomeOne(): void
    {
        $this->withOrders([$this->listedOrder(1), $this->listedOrder(2)]);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_LOOKUP_FAILED));

        $this->createCron(0, [CancelCheckoutPro::TIME_BUDGET_SECONDS, 0])->execute();

        $this->assertSame(1, $this->query['limit']);
        $this->assertSame([1], $this->evaluatedIds());
        $this->assertSame(CancelCheckoutPro::STOP_CONSECUTIVE_LOOKUP_FAILURES, $this->lastRunLog()['stop_reason']);
    }

    public function testShortBatchStartsTheNextRunFromTheBeginning(): void
    {
        $this->flagData = 4;
        $this->withOrders([$this->listedOrder(3), $this->listedOrder(5), $this->listedOrder(6)]);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN));

        $this->createCron(3)->execute();

        $this->assertSame([5, 6], $this->evaluatedIds());
        $this->assertSame([0], $this->savedLastIds());
    }

    public function testPreservedOrdersDoNotBlockTheNextOnesAndAreEvaluatedAgain(): void
    {
        $preserved = [1, 2, 3];
        foreach ([1, 2, 3, 4, 5] as $entityId) {
            $this->withOrders([$this->listedOrder($entityId)]);
        }
        $this->reloadedOrder(4, true);
        $this->reloadedOrder(5, true);
        $this->verifierMock->method('verify')->willReturnCallback(function ($order) use ($preserved) {
            return in_array($order->getEntityId(), $preserved, true)
                ? $this->decision(false, CancellationVerifier::MESSAGE_APPROVED_PAYMENT_FOUND)
                : $this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT);
        });
        $cron = $this->createCron(3);

        // Orders 4 and 5 are reached in the same run although 1 to 3 fill the first batch.
        $cron->execute();
        $this->assertSame([1, 2, 3, 4, 5], $this->evaluatedIds());
        $this->assertSame(2, $this->lastRunLog()['canceled']);
        $this->assertSame(0, $this->flagData[CancelCheckoutPro::CURSOR_LAST_ID]);
        $this->assertNull($this->flagData[CancelCheckoutPro::CURSOR_MAX_ID]);

        // The cursor went back to 0, so the preserved orders are evaluated again.
        unset($this->database[4], $this->database[5]);
        $cron->execute();
        $this->assertSame([1, 2, 3, 4, 5, 1, 2, 3], $this->evaluatedIds());
        $this->assertSame([0, 0], $this->savedLastIds());
        $this->assertSame([0, 3, 0, 3], $this->queriedCursors);
    }

    /**
     * @dataProvider invalidCursorProvider
     *
     * @param mixed $flagData
     */
    public function testInvalidCursorStartsFromTheBeginning($flagData): void
    {
        $this->flagData = $flagData;
        $this->withOrders([$this->listedOrder(1)]);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN));

        $this->cron->execute();

        $this->assertSame(0, $this->query['cursor']);
        $this->assertSame([1], $this->evaluatedIds());
        $this->assertSame([1], $this->lapStarts);
    }

    public function invalidCursorProvider(): array
    {
        $last = CancelCheckoutPro::CURSOR_LAST_ID;
        $max = CancelCheckoutPro::CURSOR_MAX_ID;

        return [
            'no flag'                 => [null],
            'text'                    => ['abc'],
            'negative'                => [-5],
            'array without the keys'  => [['id' => 3]],
            'lap without an end'      => [[$last => 3, $max => null]],
            'lap end not a number'    => [[$last => 3, $max => 'abc']],
            'cursor at the lap end'   => [[$last => 9, $max => 9]],
            'cursor after the lap end' => [[$last => 12, $max => 9]],
        ];
    }

    public function testCursorSavedAsANumberGoesOnFromItInANewLap(): void
    {
        $this->flagData = '5';
        foreach ([3, 6, 8] as $entityId) {
            $this->withOrders([$this->listedOrder($entityId)]);
        }
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN));

        $this->cron->execute();

        $this->assertSame([6, 8], $this->evaluatedIds());
        $this->assertSame([8], $this->lapStarts);
        $this->assertSame(8, $this->query['max']);
    }

    public function testLapKeepsItsEndWhenTheRunStopsBeforeIt(): void
    {
        foreach (range(1, 6) as $entityId) {
            $this->withOrders([$this->listedOrder($entityId)]);
        }
        $this->verifierMock->method('verify')->willReturnCallback(function () {
            $this->now += 100;

            return $this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN);
        });

        $this->createCron(2, [300], true)->execute();

        $this->assertSame([1, 2, 3], $this->evaluatedIds());
        $this->assertSame(
            [[CancelCheckoutPro::CURSOR_LAST_ID => 3, CancelCheckoutPro::CURSOR_MAX_ID => 6]],
            $this->savedCursors
        );
        $this->assertSame(6, $this->lastRunLog()['max_id']);
    }

    public function testPreservedOrderIsEvaluatedAgainWhileNewOrdersKeepExpiring(): void
    {
        // Each run evaluates 3 orders (100 s each, 300 s of budget) and 4 new orders expire before each run:
        // without the end of the lap, the cursor would follow the new orders and never go back to order 1.
        $nextId = 1;
        $expireOrders = function (int $count) use (&$nextId) {
            for ($i = 0; $i < $count; $i++, $nextId++) {
                $this->withOrders([$this->listedOrder($nextId)]);
            }
        };
        $this->verifierMock->method('verify')->willReturnCallback(function () {
            $this->now += 100;

            return $this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN);
        });
        $cron = $this->createCron(2, [300], true);

        $runs = [];
        foreach (range(1, 4) as $run) {
            $expireOrders(4);
            $before = count($this->evaluatedIds());
            $this->now += 86400;
            $cron->execute();
            $runs[$run] = array_slice($this->evaluatedIds(), $before);
        }

        $this->assertSame([1 => [1, 2, 3], 2 => [4], 3 => [1, 2, 3], 4 => [4, 5, 6]], $runs);
        $this->assertSame([4, 12], $this->lapStarts);
        $this->assertSame(
            [
                CancelCheckoutPro::STOP_TIME_BUDGET_REACHED,
                CancelCheckoutPro::STOP_NO_MORE_ORDERS,
                CancelCheckoutPro::STOP_TIME_BUDGET_REACHED,
                CancelCheckoutPro::STOP_TIME_BUDGET_REACHED,
            ],
            array_map(function ($saved) {
                return $saved[CancelCheckoutPro::CURSOR_MAX_ID] === null
                    ? CancelCheckoutPro::STOP_NO_MORE_ORDERS
                    : CancelCheckoutPro::STOP_TIME_BUDGET_REACHED;
            }, $this->savedCursors)
        );
        $this->assertSame([3, 0, 3, 6], $this->savedLastIds());
    }

    public function testMaxEntityIdIsReadFromTheOrderTable(): void
    {
        $maxSelectMock = $this->createMock(Select::class);
        $maxSelectMock->expects($this->once())->method('from')
            ->with('sales_order', ['max_id' => 'MAX(entity_id)'])->willReturnSelf();
        $connectionMock = $this->createMock(AdapterInterface::class);
        $connectionMock->method('select')->willReturn($maxSelectMock);
        $connectionMock->expects($this->once())->method('fetchOne')->with($maxSelectMock)->willReturn('42');
        $orderResourceMock = $this->createMock(OrderResource::class);
        $orderResourceMock->method('getConnection')->willReturn($connectionMock);
        $orderResourceMock->method('getMainTable')->willReturn('sales_order');
        $this->orderResourceMock = $orderResourceMock;

        $this->createCron()->execute();

        $this->assertSame(42, $this->query['max']);
        $this->assertSame(42, $this->lastRunLog()['max_id']);
    }

    public function testMaxEntityIdThatCannotBeReadStopsTheRunWithoutChanges(): void
    {
        $connectionMock = $this->createMock(AdapterInterface::class);
        $connectionMock->method('select')->willThrowException(new Exception('database gone'));
        $orderResourceMock = $this->createMock(OrderResource::class);
        $orderResourceMock->method('getConnection')->willReturn($connectionMock);
        $this->orderResourceMock = $orderResourceMock;
        $this->verifierMock->expects($this->never())->method('verify');

        $this->createCron()->execute();

        $this->assertSame([], $this->savedCursors);
        $this->assertSame([['fetch' => 'Cancel Checkout Pro query failed', 'error' => Exception::class]], $this->logged);
    }

    public function testCursorThatCannotBeReadStopsTheRunWithoutChanges(): void
    {
        $flagManagerMock = $this->createMock(FlagManager::class);
        $flagManagerMock->method('getFlagData')->willThrowException(new Exception('flag table gone'));
        $flagManagerMock->expects($this->never())->method('saveFlag');
        $this->flagManagerMock = $flagManagerMock;
        $this->collectionFactoryMock = $this->getMockBuilder(CollectionFactory::class)
            ->disableOriginalConstructor()
            ->setMethods(['create'])
            ->getMock();
        $this->collectionFactoryMock->expects($this->never())->method('create');
        $this->verifierMock->expects($this->never())->method('verify');

        $this->createCron()->execute();

        $this->assertSame([['fetch' => 'Cancel Checkout Pro query failed', 'error' => Exception::class]], $this->logged);
    }

    public function testCursorThatCannotBeSavedIsLogged(): void
    {
        $flagManagerMock = $this->createMock(FlagManager::class);
        $flagManagerMock->method('saveFlag')->willThrowException(new Exception('flag table gone'));
        $this->flagManagerMock = $flagManagerMock;
        $this->withOrders([$this->listedOrder(1)]);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN));

        $this->createCron()->execute();

        $this->assertContains(
            ['fetch' => 'Checkout Pro cancellation cursor not saved', 'error' => Exception::class],
            $this->logged
        );
        $this->assertSame(1, $this->lastRunLog()['evaluated']);
    }

    /**
     * @dataProvider preservedMessageProvider
     */
    public function testPreservedOrderIsNotReloadedNorChanged(string $message): void
    {
        $order = $this->listedOrder(1);
        $this->withOrders([$order]);
        $this->verifierMock->expects($this->once())->method('verify')->with($order)
            ->willReturn($this->decision(false, $message));
        $this->orderFactoryMock->expects($this->never())->method('create');

        $this->cron->execute();

        $this->assertSame(
            [[
                'fetch'    => 'Checkout Pro cancellation evaluation',
                'order_id' => 1,
                'value'    => CancellationVerifier::VALUE_PRESERVED,
                'message'  => $message,
            ]],
            $this->loggedFor(1)
        );
    }

    public function preservedMessageProvider(): array
    {
        return [
            'missing_identifier'              => [CancellationVerifier::MESSAGE_MISSING_IDENTIFIER],
            'approved_payment_found'          => [CancellationVerifier::MESSAGE_APPROVED_PAYMENT_FOUND],
            'payment_still_open'              => [CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN],
            'preference_lookup_failed'        => [CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_FAILED],
            'payment_lookup_failed'           => [CancellationVerifier::MESSAGE_PAYMENT_LOOKUP_FAILED],
            'preference_lookup_incomplete'    => [CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_INCOMPLETE],
            'payment_response_incomplete'     => [CancellationVerifier::MESSAGE_PAYMENT_RESPONSE_INCOMPLETE],
            'payment_status_unknown'          => [CancellationVerifier::MESSAGE_PAYMENT_STATUS_UNKNOWN],
            'payment_link_mismatch'           => [CancellationVerifier::MESSAGE_PAYMENT_LINK_MISMATCH],
            'payment_credentials_unavailable' => [CancellationVerifier::MESSAGE_PAYMENT_CREDENTIALS_UNAVAILABLE],
        ];
    }

    /**
     * @dataProvider allowedMessageProvider
     */
    public function testAllowedOrderIsReloadedAndCanceledOnce(string $message): void
    {
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, true);
        $this->verifierMock->method('verify')->willReturn($this->decision(true, $message));

        $this->cron->execute();

        $this->assertSame(['beginTransaction', 'lock', 'load', 'cancel', 'commit', 'expire'], $this->transactions);
        $logs = $this->loggedFor(1);
        $this->assertCount(2, $logs);
        $this->assertSame(CancellationVerifier::VALUE_ALLOWED, $logs[0]['value']);
        $this->assertSame($message, $logs[0]['message']);
        $this->assertSame('Cancel Order Id 1', $logs[1]['fetch']);
        $this->assertSame($message, $logs[1]['message']);
    }

    public function allowedMessageProvider(): array
    {
        return [
            'preference_without_payment'  => [CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT],
            'all_known_payments_terminal' => [CancellationVerifier::MESSAGE_ALL_KNOWN_PAYMENTS_TERMINAL],
        ];
    }

    /**
     * @dataProvider changedOrderProvider
     */
    public function testOrderChangedDuringTheVerificationIsNotOverwritten(array $overrides): void
    {
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, false, $overrides);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT));

        $this->cron->execute();

        $this->assertSame(CancelCheckoutPro::MESSAGE_ORDER_CHANGED, $this->lastLogFor(1)['message']);
        $this->assertSame(CancellationVerifier::VALUE_PRESERVED, $this->lastLogFor(1)['value']);
        $this->assertSame(['beginTransaction', 'lock', 'load', 'rollBack'], $this->transactions);
    }

    public function testOrderIsReadAgainUnderARowLock(): void
    {
        // The order and the payment rows are locked, as in the newer-Magento module.
        $this->lockSelectMock->expects($this->once())->method('from')
            ->with(['so' => 'sales_order'], ['entity_id'])->willReturnSelf();
        $this->lockSelectMock->expects($this->once())->method('join')
            ->with(['sop' => 'sales_order_payment'], 'sop.parent_id = so.entity_id', [])->willReturnSelf();
        $this->lockSelectMock->expects($this->once())->method('where')
            ->with('so.entity_id = ?', 1)->willReturnSelf();
        $this->lockSelectMock->expects($this->once())->method('forUpdate')->with(true)->willReturnSelf();
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, true);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT));

        $this->cron->execute();
    }

    public function testSaveFailureRollsBackAndPreservesTheOrder(): void
    {
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, true, ['save_error' => new \RuntimeException('lock wait timeout')]);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT));
        $this->preferenceExpirationMock->expects($this->never())->method('expire');

        $this->cron->execute();

        // The local write failed after order_cancel_after: no request to expire the preference.
        $this->assertSame(['beginTransaction', 'lock', 'load', 'cancel', 'rollBack'], $this->transactions);
        $this->assertSame(
            [
                'fetch'    => 'Cancel Checkout Pro failed',
                'order_id' => 1,
                'value'    => CancellationVerifier::VALUE_PRESERVED,
                'message'  => CancelCheckoutPro::MESSAGE_EVALUATION_FAILED,
                'error'    => \RuntimeException::class,
            ],
            $this->lastLogFor(1)
        );
        $this->assertSame(0, $this->lastRunLog()['canceled']);
    }

    public function testPreferenceIsExpiredOnlyAfterTheCommit(): void
    {
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, true, ['preference_transaction' => '123456-pref']);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT));

        $this->createCron()->execute();

        $this->assertSame(['beginTransaction', 'lock', 'load', 'cancel', 'commit', 'expire'], $this->transactions);
        $this->assertSame(['123456-pref'], $this->expiredPreferences);
    }

    public function testOrderThatMagentoCannotCancelIsNotVoided(): void
    {
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, false, ['can_cancel' => false]);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT));
        $this->preferenceExpirationMock->expects($this->never())->method('expire');

        $this->cron->execute();

        $this->assertSame(['beginTransaction', 'lock', 'load', 'rollBack'], $this->transactions);
        $this->assertSame(
            [
                'fetch'    => 'Checkout Pro cancellation skipped',
                'order_id' => 1,
                'value'    => CancellationVerifier::VALUE_PRESERVED,
                'message'  => CancelCheckoutPro::MESSAGE_ORDER_NOT_CANCELLABLE,
            ],
            $this->lastLogFor(1)
        );
        $this->assertSame(0, $this->lastRunLog()['canceled']);
    }

    public function testCancellationRefusedByMagentoIsRolledBack(): void
    {
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, true, ['cancel_reaches_state' => false]);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(true, CancellationVerifier::MESSAGE_ALL_KNOWN_PAYMENTS_TERMINAL));
        $this->preferenceExpirationMock->expects($this->never())->method('expire');

        $this->cron->execute();

        // The void registered in memory before Order::cancel() is not saved.
        $this->assertSame(['beginTransaction', 'lock', 'load', 'cancel', 'rollBack'], $this->transactions);
        $this->assertSame(CancelCheckoutPro::MESSAGE_ORDER_NOT_CANCELLABLE, $this->lastLogFor(1)['message']);
        $this->assertSame(0, $this->lastRunLog()['canceled']);
    }

    public function testOrderWithoutPreferenceTransactionIsNotExpiredOnMercadoPago(): void
    {
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, true, ['preference_transaction' => null]);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT));
        $this->preferenceExpirationMock->expects($this->never())->method('expire');

        $this->cron->execute();

        $this->assertSame(['beginTransaction', 'lock', 'load', 'cancel', 'commit'], $this->transactions);
        $this->assertSame(1, $this->lastRunLog()['canceled']);
    }

    public function testFailureToExpireThePreferenceKeepsTheCancellation(): void
    {
        $preferenceExpirationMock = $this->createMock(PreferenceExpiration::class);
        $preferenceExpirationMock->expects($this->once())->method('expire')
            ->willThrowException(new Exception('Operation timed out after 10001 milliseconds'));
        $this->preferenceExpirationMock = $preferenceExpirationMock;
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, true);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(true, CancellationVerifier::MESSAGE_ALL_KNOWN_PAYMENTS_TERMINAL));

        $this->createCron()->execute();

        $this->assertSame(['beginTransaction', 'lock', 'load', 'cancel', 'commit'], $this->transactions);
        $logs = $this->loggedFor(1);
        // The expiration runs right after the commit, before the success is logged.
        $this->assertSame(
            [
                'fetch'    => 'Checkout Pro preference not expired',
                'order_id' => 1,
                'error'    => Exception::class,
            ],
            $logs[count($logs) - 2]
        );
        $this->assertSame('Cancel Order Id 1', $this->lastLogFor(1)['fetch']);
        $this->assertSame(1, $this->lastRunLog()['canceled']);
    }

    /**
     * @dataProvider changedPaymentProvider
     */
    public function testPaymentChangedDuringTheVerificationIsNotOverwritten(array $overrides): void
    {
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, false, $overrides);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT));
        $this->preferenceExpirationMock->expects($this->never())->method('expire');

        $this->cron->execute();

        $this->assertSame(CancelCheckoutPro::MESSAGE_ORDER_CHANGED, $this->lastLogFor(1)['message']);
        $this->assertSame(['beginTransaction', 'lock', 'load', 'rollBack'], $this->transactions);
        $this->assertSame(0, $this->lastRunLog()['canceled']);
    }

    public function changedPaymentProvider(): array
    {
        $pending = array_merge(self::PAYMENT_DATA['additional_information'], [
            'payment_0_id'     => '1234567890',
            'payment_0_status' => 'pending',
            'mp_status'        => 'pending',
        ]);

        return [
            // The webhook of a pending payment adds the payment as the last transaction and keeps the order new.
            'pending payment notified, order still new' => [[
                'last_trans_id'          => '1234567890',
                'additional_information' => $pending,
                'additional_data'        => '{"notificationId":"n-1"}',
            ]],
            'new payment transaction only'              => [['last_trans_id' => '1234567890']],
            'payment information only'                  => [['additional_information' => $pending]],
            'notification data only'                    => [['additional_data' => '{"notificationId":"n-1"}']],
            'status changed, state still new'           => [['status' => 'payment_review_custom']],
        ];
    }

    public function changedOrderProvider(): array
    {
        return [
            'paid by the webhook'  => [['state' => Order::STATE_PROCESSING]],
            'canceled already'     => [['state' => Order::STATE_CANCELED]],
            'other payment method' => [['method' => 'mercadopago_adbpayment_cc']],
            'without payment'      => [['has_payment' => false]],
            'other preference'     => [['pref' => 'other-pref']],
            'not expired'          => [['created_at' => '2026-12-02 00:00:00']],
            'without created_at'   => [['created_at' => null]],
            'not found'            => [['entity_id' => null]],
        ];
    }

    public function testOrderCreatedAtTheExpirationLimitIsCanceled(): void
    {
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, true, ['created_at' => self::EXPIRATION]);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT));

        $this->cron->execute();
    }

    public function testFailureOnOneOrderDoesNotStopTheBatch(): void
    {
        $failingVerification = $this->listedOrder(1);
        $failingCancel = $this->listedOrder(2);
        $preserved = $this->listedOrder(3);
        $canceled = $this->listedOrder(4);
        $this->withOrders([$failingVerification, $failingCancel, $preserved, $canceled]);

        $this->reloaded[2] = $this->createMock(Order::class);
        $this->reloaded[2]->method('getEntityId')->willReturn(2);
        $this->reloaded[2]->method('getState')->willReturn(Order::STATE_NEW);
        $this->reloaded[2]->method('getExtOrderId')->willReturn('pref');
        $this->reloaded[2]->method('getCreatedAt')->willReturn(self::CREATED_AT);
        $payment = $this->getMockBuilder(\stdClass::class)->addMethods(['getMethod'])->getMock();
        $payment->method('getMethod')->willThrowException(new Exception('database gone'));
        $this->reloaded[2]->method('getPayment')->willReturn($payment);
        $this->reloadedOrder(4, true);

        $this->verifierMock->method('verify')->willReturnCallback(function ($order) {
            switch ($order->getEntityId()) {
                case 1:
                    throw new Exception('unexpected');
                case 3:
                    return $this->decision(false, CancellationVerifier::MESSAGE_APPROVED_PAYMENT_FOUND);
                default:
                    return $this->decision(true, CancellationVerifier::MESSAGE_ALL_KNOWN_PAYMENTS_TERMINAL);
            }
        });

        $this->cron->execute();

        $this->assertSame(Exception::class, $this->loggedFor(1)[0]['error']);
        $this->assertSame(CancelCheckoutPro::MESSAGE_EVALUATION_FAILED, $this->loggedFor(1)[0]['message']);
        $this->assertSame(Exception::class, $this->lastLogFor(2)['error']);
        $this->assertSame(CancelCheckoutPro::MESSAGE_EVALUATION_FAILED, $this->lastLogFor(2)['message']);
        $this->assertSame(CancellationVerifier::MESSAGE_APPROVED_PAYMENT_FOUND, $this->loggedFor(3)[0]['message']);
        $this->assertSame('Cancel Order Id 4', $this->lastLogFor(4)['fetch']);
        $this->assertSame(
            ['beginTransaction', 'lock', 'load', 'rollBack', 'beginTransaction', 'lock', 'load', 'cancel', 'commit', 'expire'],
            $this->transactions
        );
        $this->assertSame(1, $this->lastRunLog()['canceled']);
        $this->assertSame(4, $this->lastRunLog()['evaluated']);
    }

    public function testProcessOrderNeverThrows(): void
    {
        $this->verifierMock->method('verify')->willThrowException(new \TypeError('bad order'));

        $this->assertSame(
            CancelCheckoutPro::MESSAGE_EVALUATION_FAILED,
            $this->cron->processOrder($this->listedOrder(1), self::EXPIRATION)
        );
        $this->assertSame(\TypeError::class, $this->lastLogFor(1)['error']);
    }

    public function testProcessOrderReturnsTheDecisionMessage(): void
    {
        $order = $this->listedOrder(1);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN));

        $this->assertSame(
            CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN,
            $this->cron->processOrder($order, self::EXPIRATION)
        );
    }

    /**
     * Entries of the system log for an order.
     */
    private function systemLogFor(int $orderId): array
    {
        return array_values(array_filter($this->systemLogged, function ($entry) use ($orderId) {
            return isset($entry[2]['order_id']) && $entry[2]['order_id'] === $orderId;
        }));
    }

    private function systemRunSummary(): array
    {
        $runs = array_values(array_filter($this->systemLogged, function ($entry) {
            return $entry[1] === 'Mercado Pago expired order cancellation: orders preserved after a failure';
        }));
        $this->assertCount(1, $runs);

        return $runs[0];
    }

    public function testFailuresGoToTheSystemLogAlsoWithThePaymentDebugOff(): void
    {
        // The payment logger drops everything, as Magento's Payment Logger does with the debug off.
        $this->loggerMock = $this->createMock(Logger::class);
        $orders = [];
        foreach (range(1, 9) as $entityId) {
            $orders[] = $this->listedOrder($entityId);
        }
        $this->withOrders($orders);
        $this->reloadedOrder(8, false, ['can_cancel' => false]);
        $this->reloadedOrder(9, true);
        $this->verifierMock->method('verify')->willReturnCallback(function ($order) {
            switch ($order->getEntityId()) {
                case 1:
                    throw new \RuntimeException('secret detail with a token');
                case 2:
                    return $this->decision(false, CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_FAILED);
                case 3:
                    return $this->decision(false, CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_INCOMPLETE);
                case 4:
                    return $this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_CREDENTIALS_UNAVAILABLE);
                case 5:
                    return $this->decision(false, CancellationVerifier::MESSAGE_APPROVED_PAYMENT_FOUND);
                case 6:
                    return $this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_STATUS_UNKNOWN);
                case 7:
                    return $this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_LINK_MISMATCH);
                default:
                    return $this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT);
            }
        });

        $this->createCron()->execute();

        $warning = 'Mercado Pago expired order cancellation: order preserved after a failure';
        $this->assertSame(
            [['warning', $warning, [
                'order_id'        => 1,
                'reason'          => CancelCheckoutPro::MESSAGE_EVALUATION_FAILED,
                'exception_class' => \RuntimeException::class,
            ]]],
            $this->systemLogFor(1)
        );
        $this->assertSame(
            [['warning', $warning, ['order_id' => 2, 'reason' => CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_FAILED]]],
            $this->systemLogFor(2)
        );
        $this->assertSame(
            [['warning', $warning, ['order_id' => 3, 'reason' => CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_INCOMPLETE]]],
            $this->systemLogFor(3)
        );
        $this->assertSame(
            [['warning', $warning, ['order_id' => 4, 'reason' => CancellationVerifier::MESSAGE_PAYMENT_CREDENTIALS_UNAVAILABLE]]],
            $this->systemLogFor(4)
        );
        // Kept because of the payments (approved, unknown status, link mismatch), vetoed by Magento or canceled:
        // no warning, as in the newer-Magento module.
        foreach ([5, 6, 7, 8, 9] as $orderId) {
            $this->assertSame([], $this->systemLogFor($orderId), 'order '.$orderId);
        }
        $this->assertSame(
            [
                'warning',
                'Mercado Pago expired order cancellation: orders preserved after a failure',
                [
                    'method'          => ConfigCheckoutPro::METHOD,
                    'cursor'          => 0,
                    'max_id'          => 9,
                    'batches'         => 1,
                    'evaluated'       => 9,
                    'cancelled'       => 1,
                    'failed'          => 4,
                    'next'            => 0,
                    'stop_reason'     => CancelCheckoutPro::STOP_NO_MORE_ORDERS,
                    'elapsed_seconds' => 0,
                ],
            ],
            $this->systemRunSummary()
        );
        $this->assertCount(5, $this->systemLogged);

        $serialized = json_encode($this->systemLogged);
        $this->assertStringNotContainsString('secret', $serialized);
        $this->assertStringNotContainsString('token', $serialized);
        $this->assertStringNotContainsString('"exception"', $serialized);
    }

    public function testRunWithoutFailuresWritesNothingToTheSystemLog(): void
    {
        $this->withOrders([$this->listedOrder(1), $this->listedOrder(2), $this->listedOrder(3)]);
        $this->reloadedOrder(3, true);
        $this->verifierMock->method('verify')->willReturnCallback(function ($order) {
            switch ($order->getEntityId()) {
                case 1:
                    return $this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN);
                case 2:
                    return $this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_STATUS_UNKNOWN);
                default:
                    return $this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT);
            }
        });

        $this->cron->execute();

        $this->assertSame([], $this->systemLogged);
    }

    public function testStopOnLookupFailuresWritesTheSummary(): void
    {
        foreach (range(1, 12) as $entityId) {
            $this->withOrders([$this->listedOrder($entityId)]);
        }
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(false, CancellationVerifier::MESSAGE_PAYMENT_LOOKUP_FAILED));

        $this->cron->execute();

        $summary = $this->systemRunSummary();
        $this->assertSame('warning', $summary[0]);
        $this->assertSame(10, $summary[2]['failed']);
        $this->assertSame(10, $summary[2]['evaluated']);
        $this->assertSame(CancelCheckoutPro::STOP_CONSECUTIVE_LOOKUP_FAILURES, $summary[2]['stop_reason']);
        $this->assertCount(11, $this->systemLogged);
    }

    public function testPreferenceNotExpiredGoesToTheSystemLog(): void
    {
        $preferenceExpirationMock = $this->createMock(PreferenceExpiration::class);
        $preferenceExpirationMock->method('expire')
            ->willThrowException(new Exception('Operation timed out after 10001 milliseconds'));
        $this->preferenceExpirationMock = $preferenceExpirationMock;
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, true);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT));

        $this->createCron()->execute();

        $this->assertSame(
            [['warning', 'Mercado Pago expired order cancellation: preference not expired', [
                'order_id'        => 1,
                'reason'          => CancelCheckoutPro::REASON_PREFERENCE_NOT_EXPIRED,
                'exception_class' => Exception::class,
            ]]],
            $this->systemLogged
        );
        $this->assertStringNotContainsString('timed out', json_encode($this->systemLogged));
    }

    public function testQueryAndCursorFailuresGoToTheSystemLog(): void
    {
        $flagManagerMock = $this->createMock(FlagManager::class);
        $flagManagerMock->method('saveFlag')->willThrowException(new Exception('flag table gone'));
        $this->flagManagerMock = $flagManagerMock;
        $this->failingQuery = 1;

        $this->createCron()->execute();

        $context = ['method' => ConfigCheckoutPro::METHOD, 'exception_class' => Exception::class];
        $this->assertContains(
            ['warning', 'Mercado Pago expired order cancellation query failed', $context],
            $this->systemLogged
        );
        $this->assertContains(
            ['warning', 'Mercado Pago expired order cancellation cursor not saved', $context],
            $this->systemLogged
        );
        $this->assertSame(CancelCheckoutPro::STOP_QUERY_FAILED, $this->systemRunSummary()[2]['stop_reason']);
        $this->assertSame(0, $this->systemRunSummary()[2]['failed']);
    }

    public function testSystemLogFailureDoesNotChangeTheRun(): void
    {
        $this->systemLoggerMock = $this->createMock(LoggerInterface::class);
        $this->systemLoggerMock->method('warning')->willThrowException(new \RuntimeException('disk full'));
        $this->withOrders([$this->listedOrder(1), $this->listedOrder(2)]);
        $this->reloadedOrder(2, true);
        $this->verifierMock->method('verify')->willReturnCallback(function ($order) {
            return $order->getEntityId() === 1
                ? $this->decision(false, CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_FAILED)
                : $this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT);
        });

        $this->createCron()->execute();

        $this->assertSame(CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_FAILED, $this->lastLogFor(1)['message']);
        $this->assertSame(1, $this->lastRunLog()['canceled']);
        $this->assertSame([0], $this->savedLastIds());
        $this->assertSame(['pref'], $this->expiredPreferences);
    }

    public function testPreferenceIsExpiredBeforeTheSuccessIsLogged(): void
    {
        $this->loggerMock = $this->createMock(Logger::class);
        $this->loggerMock->method('debug')->willReturnCallback(function ($data) {
            $this->logged[] = $data;
            $this->transactions[] = 'log:'.$data['fetch'];
        });
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, true);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT));

        $this->createCron()->execute();

        $this->assertSame(
            [
                'log:Checkout Pro cancellation evaluation',
                'beginTransaction', 'lock', 'load', 'cancel', 'commit',
                'expire',
                'log:Cancel Order Id 1',
                'log:Checkout Pro cancellation run',
            ],
            $this->transactions
        );
    }

    public function testPaymentLoggerFailureDoesNotStopTheExpirationNorTheBatch(): void
    {
        // Every entry of the payment debug log fails (payment.log not writable, for example).
        $this->loggerMock = $this->createMock(Logger::class);
        $this->loggerMock->method('debug')->willThrowException(new \RuntimeException('payment.log is not writable'));
        $this->withOrders([$this->listedOrder(1), $this->listedOrder(2), $this->listedOrder(3)]);
        $this->reloadedOrder(1, true);
        $this->reloadedOrder(3, true);
        $verified = [];
        $this->verifierMock->method('verify')->willReturnCallback(function ($order) use (&$verified) {
            $verified[] = $order->getEntityId();

            return $order->getEntityId() === 2
                ? $this->decision(false, CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_FAILED)
                : $this->decision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT);
        });

        $this->createCron()->execute();

        // Order 1 stays canceled and its preference is expired once; orders 2 and 3 are evaluated too.
        $this->assertSame([1, 2, 3], $verified);
        $this->assertSame(['pref', 'pref'], $this->expiredPreferences);
        $this->assertSame(
            [
                'beginTransaction', 'lock', 'load', 'cancel', 'commit', 'expire',
                'beginTransaction', 'lock', 'load', 'cancel', 'commit', 'expire',
            ],
            $this->transactions
        );
        $this->assertSame([0], $this->savedLastIds());
        // The system log still gets the failure and the summary.
        $this->assertCount(2, $this->systemLogged);
        $this->assertSame(2, $this->systemRunSummary()[2]['cancelled']);
    }

    public function testPaymentLoggerFailureOnAFailedOrderKeepsTheBatchGoing(): void
    {
        $this->loggerMock = $this->createMock(Logger::class);
        $this->loggerMock->method('debug')->willThrowException(new \RuntimeException('payment.log is not writable'));
        $this->withOrders([$this->listedOrder(1), $this->listedOrder(2)]);
        $this->reloadedOrder(2, true);
        $this->verifierMock->method('verify')->willReturnCallback(function ($order) {
            if ($order->getEntityId() === 1) {
                throw new \RuntimeException('unexpected');
            }

            return $this->decision(true, CancellationVerifier::MESSAGE_ALL_KNOWN_PAYMENTS_TERMINAL);
        });

        $this->createCron()->execute();

        $this->assertSame(['pref'], $this->expiredPreferences);
        $this->assertSame(
            ['warning', 'Mercado Pago expired order cancellation: order preserved after a failure', [
                'order_id'        => 1,
                'reason'          => CancelCheckoutPro::MESSAGE_EVALUATION_FAILED,
                'exception_class' => \RuntimeException::class,
            ]],
            $this->systemLogged[0]
        );
    }

    public function testCursorThatCannotBeReadGoesToTheSystemLog(): void
    {
        $flagManagerMock = $this->createMock(FlagManager::class);
        $flagManagerMock->method('getFlagData')->willThrowException(new Exception('flag table gone'));
        $this->flagManagerMock = $flagManagerMock;

        $this->createCron()->execute();

        $this->assertSame(
            [[
                'warning',
                'Mercado Pago expired order cancellation query failed',
                ['method' => ConfigCheckoutPro::METHOD, 'exception_class' => Exception::class],
            ]],
            $this->systemLogged
        );
    }

    public function testLogsCarryNoPaymentPayload(): void
    {
        $this->withOrders([$this->listedOrder(1)]);
        $this->reloadedOrder(1, true);
        $this->verifierMock->method('verify')
            ->willReturn($this->decision(true, CancellationVerifier::MESSAGE_ALL_KNOWN_PAYMENTS_TERMINAL));

        $this->cron->execute();

        foreach ($this->logged as $entry) {
            $this->assertSame([], array_diff(
                array_keys($entry),
                [
                    'fetch', 'order_id', 'value', 'message', 'error', 'cursor', 'max_id', 'batches', 'evaluated',
                    'canceled', 'next', 'stop_reason',
                ]
            ));
        }
    }
}
