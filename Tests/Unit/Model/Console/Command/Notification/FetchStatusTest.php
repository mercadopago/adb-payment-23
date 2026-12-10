<?php

namespace Tests\Unit\Model\Console\Command\Notification;

use Error;
use Exception;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use MercadoPago\AdbPayment\Gateway\Response\FetchPaymentHandler;
use MercadoPago\AdbPayment\Model\Console\Command\Notification\FetchStatus;
use MercadoPago\AdbPayment\Model\MPApi\Notification;
use MercadoPago\AdbPayment\Model\MPApi\NotificationNotFoundException;
use MercadoPago\AdbPayment\Model\Notification\AppliedPaymentChecker;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TypeError;

class FetchStatusTest extends TestCase
{
    /**
     * Persisted order while the status is fetched.
     */
    private const PENDING_VERSION = [
        'state'                  => 'new',
        'status'                 => 'pending',
        'total_paid'             => null,
        'last_trans_id'          => '193949323612',
        'additional_information' => '{"mp_status":"pending"}',
    ];

    /**
     * Persisted order after a notification approved it.
     */
    private const APPROVED_VERSION = [
        'state'                  => 'processing',
        'status'                 => 'processing',
        'total_paid'             => '115.0000',
        'last_trans_id'          => '193949323612-capture',
        'additional_information' => '{"mp_status":"approved"}',
    ];

    /**
     * @var Logger|MockObject
     */
    private $loggerMock;

    /**
     * @var LoggerInterface|MockObject
     */
    private $systemLoggerMock;

    /**
     * @var OrderRepositoryInterface|MockObject
     */
    private $orderRepositoryMock;

    /**
     * @var OrderFactory|MockObject
     */
    private $orderFactoryMock;

    /**
     * @var AdapterInterface|MockObject
     */
    private $connectionMock;

    /**
     * @var OrderResource|MockObject
     */
    private $orderResourceMock;

    /**
     * @var Select|MockObject
     */
    private $selectMock;

    /**
     * @var Order|MockObject
     */
    private $orderMock;

    /**
     * @var Payment|MockObject
     */
    private $paymentMock;

    /**
     * @var FetchStatus
     */
    private $fetchStatus;

    /**
     * @var Notification|MockObject
     */
    private $mpApiNotificationMock;

    /**
     * Additional information of the payment mock, when a test sets it (see paymentWithTheStatusOf()).
     *
     * @var array|null
     */
    private $paymentInformation = null;

    public function setUp(): void
    {
        $this->loggerMock = $this->createMock(Logger::class);
        $this->systemLoggerMock = $this->createMock(LoggerInterface::class);
        $this->orderRepositoryMock = $this->createMock(OrderRepositoryInterface::class);

        $this->paymentMock = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAdditionalData', 'setAdditionalData', 'getAdditionalInformation', 'update', 'getOrder'])
            ->getMock();

        $this->orderMock = $this->createOrderMock($this->paymentMock);
        $this->paymentMock->method('getOrder')->willReturn($this->orderMock);

        $this->orderFactoryMock = $this->getMockBuilder(OrderFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $this->orderFactoryMock->method('create')->willReturn($this->orderMock);

        $this->selectMock = $this->createMock(Select::class);
        $this->selectMock->method('from')->willReturnSelf();
        $this->selectMock->method('joinLeft')->willReturnSelf();
        $this->selectMock->method('where')->willReturnSelf();
        $this->selectMock->method('forUpdate')->willReturnSelf();

        $this->connectionMock = $this->createMock(AdapterInterface::class);
        $this->connectionMock->method('select')->willReturn($this->selectMock);
        $this->connectionMock->method('fetchRow')->willReturn(self::PENDING_VERSION);

        $this->orderResourceMock = $this->createOrderResourceMock($this->connectionMock);
        $this->mpApiNotificationMock = $this->createMock(Notification::class);

        $this->fetchStatus = new FetchStatus(
            $this->loggerMock,
            $this->orderRepositoryMock,
            $this->orderFactoryMock,
            $this->orderResourceMock,
            $this->systemLoggerMock,
            $this->mpApiNotificationMock,
            new AppliedPaymentChecker()
        );
    }

    public function testFetchUsesTheNotificationIdReceived()
    {
        $this->paymentMock->expects($this->never())->method('getAdditionalData');
        $this->paymentMock->expects($this->once())
            ->method('setAdditionalData')
            ->with('{"notificationId":"P-123"}');
        $this->paymentMock->expects($this->once())->method('update')->with(true);
        $this->orderRepositoryMock->expects($this->once())->method('save')->with($this->orderMock);
        // A notification brings the newest status: it is saved without the check of the reconciliation.
        $this->connectionMock->expects($this->never())->method('fetchRow');
        $this->orderResourceMock->expects($this->never())->method('beginTransaction');

        $this->assertSame($this->orderMock, $this->fetchStatus->fetch(10, 'P-123'));
    }

    public function testFetchUpdatesANewInstanceOfTheOrderAndNotTheOneOfTheRepository()
    {
        // The Checkout Pro notification registers the child transaction as pending in the order instance it got from
        // the repository. Capturing on that instance keeps the invoice open on the first approval.
        $this->orderRepositoryMock->expects($this->never())->method('get');
        $this->orderMock->expects($this->once())->method('load')->with(10);
        $this->paymentMock->expects($this->once())->method('update')->with(true);
        $this->orderRepositoryMock->expects($this->once())->method('save')->with($this->orderMock);

        $this->assertSame($this->orderMock, $this->fetchStatus->fetch(10, 'P-123'));
        $this->assertFalse($this->paymentMock->getIsTransactionPending());
    }

    public function testFetchFailsForAnOrderThatDoesNotExist()
    {
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['load', 'getId'])
            ->getMock();
        $order->method('getId')->willReturn(null);
        $orderFactory = $this->getMockBuilder(OrderFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $orderFactory->method('create')->willReturn($order);
        $fetchStatus = new FetchStatus(
            $this->loggerMock,
            $this->orderRepositoryMock,
            $orderFactory,
            $this->orderResourceMock,
            $this->systemLoggerMock,
            $this->mpApiNotificationMock,
            new AppliedPaymentChecker()
        );

        $this->expectException(NoSuchEntityException::class);

        $fetchStatus->fetch(99, 'P-123');
    }

    public function testFetchWithoutNotificationIdUsesTheSavedOne()
    {
        $this->paymentMock->method('getAdditionalData')->willReturn('{"notificationId":"TP-456"}');
        $this->paymentMock->expects($this->never())->method('getAdditionalInformation');
        $this->paymentMock->expects($this->once())
            ->method('setAdditionalData')
            ->with('{"notificationId":"TP-456"}');
        $this->paymentMock->expects($this->once())->method('update')->with(true);
        $this->orderRepositoryMock->expects($this->once())->method('save')->with($this->orderMock);

        $this->assertSame($this->orderMock, $this->fetchStatus->fetch(10));
    }

    /**
     * @dataProvider additionalDataWithoutNotificationIdProvider
     *
     * @param string|null $additionalData
     */
    public function testFetchWithoutNotificationIdUsesTheMercadoPagoPayment($additionalData)
    {
        $this->paymentMock->method('getAdditionalData')->willReturn($additionalData);
        $this->paymentMock->method('getAdditionalInformation')->with('mp_payment_id')->willReturn(1319471934);
        $this->paymentMock->expects($this->once())
            ->method('setAdditionalData')
            ->with('{"notificationId":"P-1319471934"}');
        $this->paymentMock->expects($this->once())->method('update')->with(true);
        $this->orderRepositoryMock->expects($this->once())->method('save')->with($this->orderMock);

        $this->assertSame($this->orderMock, $this->fetchStatus->fetch(10, null));
    }

    /**
     * @return array
     */
    public function additionalDataWithoutNotificationIdProvider()
    {
        return [
            'no additional data'            => [null],
            'empty additional data'         => [''],
            'response of the card checkout' => ['{"RESULT_CODE":1,"id":1319471934}'],
            'empty notification id'         => ['{"notificationId":null}'],
        ];
    }

    /**
     * @dataProvider paymentWithoutMercadoPagoPaymentIdProvider
     *
     * @param mixed $mpPaymentId
     */
    public function testFetchWithoutAnyNotificationIdDoesNotCallMercadoPago($mpPaymentId)
    {
        $this->paymentMock->method('getAdditionalData')->willReturn(null);
        $this->paymentMock->method('getAdditionalInformation')->with('mp_payment_id')->willReturn($mpPaymentId);
        $this->paymentMock->expects($this->never())->method('setAdditionalData');
        $this->paymentMock->expects($this->never())->method('update');
        $this->orderRepositoryMock->expects($this->never())->method('save');
        $this->systemLoggerMock->expects($this->once())
            ->method('warning')
            ->with('Mercado Pago order status not updated', [
                'order_id' => 10,
                'reason'   => FetchStatus::REASON_NO_NOTIFICATION_ID,
            ]);

        $this->assertSame($this->orderMock, $this->fetchStatus->fetch(10));
    }

    /**
     * @dataProvider paymentWithoutMercadoPagoPaymentIdProvider
     *
     * @param mixed $mpPaymentId
     */
    public function testReconcileFailsWithoutAnyNotificationId($mpPaymentId)
    {
        $this->paymentMock->method('getAdditionalData')->willReturn(null);
        $this->paymentMock->method('getAdditionalInformation')->with('mp_payment_id')->willReturn($mpPaymentId);

        $this->assertSame(FetchStatus::REASON_NO_NOTIFICATION_ID, $this->fetchStatus->reconcile(10));
    }

    /**
     * @return array
     */
    public function paymentWithoutMercadoPagoPaymentIdProvider()
    {
        return [
            'no payment id'              => [null],
            'two cards payment id'       => ['1319471934_1319471935'],
            'checkout pro preference id' => ['667884398-d6f54d3b-8be0-40d1-8bdd-e31fbd8a1091'],
        ];
    }

    public function testFetchLogsAControlledReasonWhenTheUpdateFailsAndSavesTheOrder()
    {
        $output = $this->createMock(OutputInterface::class);
        $output->expects($this->atLeastOnce())->method('writeln');
        $this->fetchStatus->setOutput($output);

        $this->paymentMock->method('update')
            ->willThrowException(new Exception('Invalid request {"message":"remote detail"}'));
        $this->systemLoggerMock->expects($this->once())
            ->method('warning')
            ->with('Mercado Pago order status not updated', [
                'order_id'        => 10,
                'reason'          => FetchStatus::REASON_UPDATE_FAILED,
                'exception_class' => Exception::class,
            ]);
        $this->orderRepositoryMock->expects($this->once())->method('save')->with($this->orderMock);

        $this->assertSame($this->orderMock, $this->fetchStatus->fetch(10, 'P-123'));
    }

    public function testReconcileFailsWhenTheUpdateFails()
    {
        $this->paymentMock->method('getAdditionalData')->willReturn('{"notificationId":"P-123"}');
        $this->paymentMock->method('update')->willThrowException(new Exception('Invalid request'));

        $this->assertSame(FetchStatus::REASON_UPDATE_FAILED, $this->fetchStatus->reconcile(10));
    }

    /**
     * Review #48 (skhalil_meli): the update can change the order before it fails; that partial state is not saved.
     */
    public function testReconcileDoesNotSaveAnOrderWhoseUpdateFailed()
    {
        $this->paymentMock->method('getAdditionalData')->willReturn('{"notificationId":"P-123"}');
        $this->paymentMock->method('update')->willReturnCallback(function () {
            $this->orderMock->setData('total_paid', 115);

            throw new Exception('Notice: Undefined index: payment_method_info');
        });
        $this->orderRepositoryMock->expects($this->never())->method('save');
        $this->orderResourceMock->expects($this->never())->method('beginTransaction');
        $this->orderMock->expects($this->never())->method('setState');
        $this->systemLoggerMock->expects($this->once())
            ->method('warning')
            ->with('Mercado Pago order status not updated', [
                'order_id'        => 10,
                'reason'          => FetchStatus::REASON_UPDATE_FAILED,
                'exception_class' => Exception::class,
            ]);

        $this->assertSame(FetchStatus::REASON_UPDATE_FAILED, $this->fetchStatus->reconcile(10));
    }

    /**
     * PSW-5144: a PHP Error of the update (as the gettext _() of FetchPaymentHandler on a PHP without ext-gettext)
     * is a failure of the order with the controlled reason too, and nothing is saved.
     */
    public function testReconcileDoesNotSaveAnOrderWhoseUpdateThrewAPhpError()
    {
        $this->paymentMock->method('getAdditionalData')->willReturn('{"notificationId":"P-123"}');
        $this->paymentMock->method('update')->willReturnCallback(function () {
            $this->orderMock->setData('total_invoiced', 115);

            throw new Error('Call to undefined function MercadoPago\AdbPayment\Gateway\Response\_()');
        });
        $this->orderRepositoryMock->expects($this->never())->method('save');
        $this->orderResourceMock->expects($this->never())->method('beginTransaction');
        $this->orderMock->expects($this->never())->method('setState');
        $this->systemLoggerMock->expects($this->once())
            ->method('warning')
            ->with('Mercado Pago order status not updated', [
                'order_id'        => 10,
                'reason'          => FetchStatus::REASON_UPDATE_FAILED,
                'exception_class' => Error::class,
            ]);

        $this->assertSame(FetchStatus::REASON_UPDATE_FAILED, $this->fetchStatus->reconcile(10));
    }

    /**
     * fetch() with a notification id goes on and saves only after an Exception, as before: a PHP Error is thrown,
     * with the controlled reason logged, and the order is not saved.
     */
    public function testFetchWithANotificationIdThrowsAPhpErrorOfTheUpdateWithoutSaving()
    {
        $error = new TypeError('Argument 1 passed must be of the type array');
        $this->paymentMock->method('update')->willThrowException($error);
        $this->orderRepositoryMock->expects($this->never())->method('save');
        $this->systemLoggerMock->expects($this->once())
            ->method('warning')
            ->with('Mercado Pago order status not updated', [
                'order_id'        => 10,
                'reason'          => FetchStatus::REASON_UPDATE_FAILED,
                'exception_class' => TypeError::class,
            ]);

        try {
            $this->fetchStatus->fetch(10, 'P-123');
            $this->fail('The PHP error was not thrown.');
        } catch (TypeError $exc) {
            $this->assertSame($error, $exc);
        }
    }

    /**
     * Review #48 (skhalil_meli): a notification Mercado Pago does not know (HTTP 404) is a failure of the order only.
     */
    public function testReconcileReportsANotificationMercadoPagoDoesNotKnow()
    {
        $this->paymentMock->method('getAdditionalData')->willReturn('{"notificationId":"P-99999999999"}');
        $this->paymentMock->method('update')->willThrowException(
            new NotificationNotFoundException('Invalid request to asgard notification: {"status":404}')
        );
        $this->orderRepositoryMock->expects($this->never())->method('save');
        $this->systemLoggerMock->expects($this->once())
            ->method('warning')
            ->with('Mercado Pago order status not updated', [
                'order_id'        => 10,
                'reason'          => FetchStatus::REASON_NOT_FOUND,
                'exception_class' => NotificationNotFoundException::class,
            ]);

        $this->assertSame(FetchStatus::REASON_NOT_FOUND, $this->fetchStatus->reconcile(10));
    }

    public function testReconcileSavesTheOrderInATransactionWhenThePersistedOrderDidNotChange()
    {
        $this->paymentMock->method('getAdditionalData')->willReturn('{"notificationId":"P-123"}');
        $this->paymentMock->expects($this->once())->method('update')->with(true);
        $this->selectMock->expects($this->exactly(2))
            ->method('forUpdate')
            ->withConsecutive([false], [true])
            ->willReturnSelf();
        $this->selectMock->expects($this->atLeastOnce())
            ->method('from')
            ->with(['so' => 'prefix_sales_order'], $this->anything())
            ->willReturnSelf();
        $this->orderResourceMock->expects($this->once())->method('beginTransaction');
        $this->orderRepositoryMock->expects($this->once())->method('save')->with($this->orderMock);
        $this->orderResourceMock->expects($this->once())->method('commit');
        $this->orderResourceMock->expects($this->never())->method('rollBack');

        $this->assertSame(FetchStatus::RESULT_UPDATED, $this->fetchStatus->reconcile(10));
    }

    public function testReconcileDoesNotSaveOverAnApprovalSavedWhileItFetched()
    {
        // The cron reads the order as pending and gets "pending" from Mercado Pago. Before its save, the notification
        // saves the approval: the pending data of the cron must not be saved over it.
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->selectMock);
        $connection->expects($this->exactly(2))
            ->method('fetchRow')
            ->willReturnOnConsecutiveCalls(self::PENDING_VERSION, self::APPROVED_VERSION);
        $orderResource = $this->createOrderResourceMock($connection);
        $orderResource->expects($this->once())->method('beginTransaction');
        $orderResource->expects($this->once())->method('rollBack');
        $orderResource->expects($this->never())->method('commit');
        $fetchStatus = new FetchStatus(
            $this->loggerMock,
            $this->orderRepositoryMock,
            $this->orderFactoryMock,
            $orderResource,
            $this->systemLoggerMock,
            $this->mpApiNotificationMock,
            new AppliedPaymentChecker()
        );

        $this->paymentMock->method('getAdditionalData')->willReturn('{"notificationId":"P-123"}');
        $this->paymentMock->expects($this->once())->method('update')->with(true);
        $this->orderRepositoryMock->expects($this->never())->method('save');
        $this->systemLoggerMock->expects($this->once())
            ->method('warning')
            ->with('Mercado Pago order status not updated', [
                'order_id' => 10,
                'reason'   => FetchStatus::REASON_ORDER_CHANGED,
            ]);

        $this->assertSame(FetchStatus::REASON_ORDER_CHANGED, $fetchStatus->reconcile(10));
    }

    public function testReconcileRollsBackWhenTheSaveFails()
    {
        $this->paymentMock->method('getAdditionalData')->willReturn('{"notificationId":"P-123"}');
        $this->orderRepositoryMock->method('save')->willThrowException(new Exception('Lock wait timeout'));
        $this->orderResourceMock->expects($this->once())->method('beginTransaction');
        $this->orderResourceMock->expects($this->once())->method('rollBack');
        $this->orderResourceMock->expects($this->never())->method('commit');

        $this->expectException(Exception::class);

        $this->fetchStatus->reconcile(10);
    }

    public function testFetchKeepsTheOrderPendingWhenThereIsNoUpdate()
    {
        $this->orderMock->method('getState')->willReturn(Order::STATE_PAYMENT_REVIEW);
        $this->orderMock->method('getStatus')->willReturn(Order::STATE_PAYMENT_REVIEW);
        $this->orderMock->expects($this->once())->method('setState')->with(Order::STATE_NEW);
        $this->orderMock->expects($this->once())->method('setStatus')->with('pending');

        $this->fetchStatus->fetch(10, 'P-123');
    }

    public function testFetchKeepsTheStateOfAnOrderAlreadyProcessed()
    {
        $this->orderMock->method('getState')->willReturn(Order::STATE_PAYMENT_REVIEW);
        $this->orderMock->method('getStatus')->willReturn(Order::STATE_PROCESSING);
        $this->orderMock->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);
        $this->orderMock->expects($this->never())->method('setStatus');

        $this->fetchStatus->fetch(10, 'P-123');
    }

    /**
     * PSW-5150: the cron ran the payment update on every run for an order whose payment did not change (a Pix or a
     * boleto pending for days), and each update added "There is no update for the payment." to the history. When
     * Mercado Pago returns the payment the order already has, the reconciliation ends without the update and
     * without saving, and the result is not a failure.
     *
     * @dataProvider unchangedPaymentProvider
     */
    public function testReconcileOfAnUnchangedPaymentNeitherUpdatesNorSaves($status, $statusDetail, $state, $orderStatus)
    {
        $data = $this->notification($status, $statusDetail);
        $this->paymentWithTheStatusOf($data);
        $this->orderMock->method('getState')->willReturn($state);
        $this->orderMock->method('getStatus')->willReturn($orderStatus);
        $this->mpApiNotificationMock->expects($this->once())->method('get')
            ->with('P-194343676940', '0')->willReturn($data);
        $this->paymentMock->expects($this->never())->method('update');
        $this->paymentMock->expects($this->never())->method('setAdditionalData');
        $this->orderRepositoryMock->expects($this->never())->method('save');
        $this->orderResourceMock->expects($this->never())->method('beginTransaction');
        $this->orderMock->expects($this->never())->method('setState');
        $this->systemLoggerMock->expects($this->never())->method('warning');

        $this->assertSame(FetchStatus::RESULT_UNCHANGED, $this->fetchStatus->reconcile(10));
    }

    /**
     * @return array
     */
    public function unchangedPaymentProvider()
    {
        return [
            'pix pending'    => ['pending', 'pending_waiting_transfer', Order::STATE_NEW, 'pending'],
            'boleto pending' => ['pending', 'pending_waiting_payment', Order::STATE_NEW, 'pending'],
            'approved'       => ['approved', 'accredited', Order::STATE_PROCESSING, Order::STATE_PROCESSING],
        ];
    }

    /**
     * PSW-5150: a payment that changed on Mercado Pago (pending, then approved) is still updated and saved with the
     * check of the reconciliation (saveIfUnchanged()).
     */
    public function testReconcileOfAChangedPaymentStillUpdatesAndSaves()
    {
        $this->paymentWithTheStatusOf($this->notification('pending', 'pending_waiting_transfer'));
        $this->orderMock->method('getState')->willReturn(Order::STATE_NEW);
        $this->orderMock->method('getStatus')->willReturn('pending');
        $this->mpApiNotificationMock->method('get')->willReturn($this->notification('approved', 'accredited'));
        $this->paymentMock->expects($this->once())->method('setAdditionalData')
            ->with('{"notificationId":"P-194343676940"}');
        $this->paymentMock->expects($this->once())->method('update')->with(true);
        $this->orderResourceMock->expects($this->once())->method('beginTransaction');
        $this->orderRepositoryMock->expects($this->once())->method('save')->with($this->orderMock);
        $this->orderResourceMock->expects($this->once())->method('commit');

        $this->assertSame(FetchStatus::RESULT_UPDATED, $this->fetchStatus->reconcile(10));
    }

    /**
     * PSW-5150: the payment saved at the order creation (Pix: status pending, no payments yet) is updated by the
     * first reconciliation, which saves its payments; the next one finds them unchanged.
     */
    public function testTheFirstReconciliationOfAPaymentIsStillUpdated()
    {
        $information = ['mp_status' => 'pending', 'mp_payment_id' => 194343676940];
        $this->paymentMock->method('getAdditionalData')->willReturn(null);
        $this->paymentMock->method('getAdditionalInformation')->willReturnCallback(
            function ($key = null) use ($information) {
                return $key === null ? $information : ($information[$key] ?? null);
            }
        );
        $this->orderMock->method('getState')->willReturn(Order::STATE_NEW);
        $this->orderMock->method('getStatus')->willReturn('pending');
        $this->mpApiNotificationMock->method('get')
            ->with('P-194343676940')
            ->willReturn($this->notification('pending', 'pending_waiting_transfer'));
        $this->paymentMock->expects($this->once())->method('update')->with(true);
        $this->orderRepositoryMock->expects($this->once())->method('save');

        $this->assertSame(FetchStatus::RESULT_UPDATED, $this->fetchStatus->reconcile(10));
    }

    /**
     * PSW-5150: a failure to read the notification for the check is a failed update, as before: an unknown
     * notification (HTTP 404) does not count as a general failure of the cron, and nothing is saved.
     *
     * @dataProvider checkFailureProvider
     */
    public function testAFailureOfTheCheckIsAFailedUpdateWithoutSaving($failure, $reason)
    {
        $this->paymentMock->method('getAdditionalData')->willReturn('{"notificationId":"P-194343676940"}');
        $this->mpApiNotificationMock->method('get')->willThrowException($failure);
        $this->paymentMock->expects($this->never())->method('update');
        $this->orderRepositoryMock->expects($this->never())->method('save');
        $this->orderResourceMock->expects($this->never())->method('beginTransaction');
        $this->systemLoggerMock->expects($this->once())
            ->method('warning')
            ->with('Mercado Pago order status not updated', [
                'order_id'        => 10,
                'reason'          => $reason,
                'exception_class' => get_class($failure),
            ]);

        $this->assertSame($reason, $this->fetchStatus->reconcile(10));
    }

    /**
     * @return array
     */
    public function checkFailureProvider()
    {
        return [
            'unknown notification' => [
                new NotificationNotFoundException('Invalid request to asgard notification: {"status":404}'),
                FetchStatus::REASON_NOT_FOUND,
            ],
            'timeout'              => [new Exception('Read timed out'), FetchStatus::REASON_UPDATE_FAILED],
        ];
    }

    /**
     * The webhooks (fetchFromNotification()) are checked by the controllers: fetch() with a notification id does
     * not read the notification again.
     */
    public function testFetchWithANotificationIdDoesNotCheckThePaymentAgain()
    {
        $this->paymentWithTheStatusOf($this->notification('pending', 'pending_waiting_transfer'));
        $this->mpApiNotificationMock->expects($this->never())->method('get');
        $this->paymentMock->expects($this->once())->method('update')->with(true);
        $this->orderRepositoryMock->expects($this->once())->method('save');

        $this->fetchStatus->fetchFromNotification(10, 'P-194343676940');
    }

    /**
     * A Pix notification, as the Mercado Pago API returns it.
     *
     * @param string $status
     * @param string $statusDetail
     *
     * @return array
     */
    private function notification($status, $statusDetail)
    {
        return [
            'transaction_id'   => '194343676940',
            'status'           => $status,
            'notification_id'  => 'P-194343676940',
            'payments_details' => [
                [
                    'id'                  => 194343676940,
                    'payment_method_id'   => 'pix',
                    'total_amount'        => 115.0,
                    'paid_amount'         => $status === 'approved' ? 115.0 : 0,
                    'status'              => $status,
                    'status_detail'       => $statusDetail,
                    'payment_method_info' => ['last_four_digits' => '', 'installments' => 1],
                ],
            ],
        ];
    }

    /**
     * Make the payment mock have the additional information the real FetchPaymentHandler saved for the data (a
     * previous reconciliation), and the notification id of the payment.
     *
     * @param array $data
     *
     * @return void
     */
    private function paymentWithTheStatusOf(array $data)
    {
        $handled = $this->createMock(Payment::class);
        $handledOrder = $this->createMock(Order::class);
        $handledOrder->method('getStatus')->willReturn(Order::STATE_PROCESSING);
        $handled->method('getOrder')->willReturn($handledOrder);
        $this->paymentInformation = [];
        $handled->method('setAdditionalInformation')->willReturnCallback(
            function ($key, $value) use ($handled) {
                $this->paymentInformation[$key] = $value;

                return $handled;
            }
        );
        $handled->method('getAdditionalInformation')->willReturnCallback(
            function ($key = null) {
                return $this->paymentInformation[$key] ?? null;
            }
        );
        $paymentDataObject = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDataObject->method('getPayment')->willReturn($handled);
        (new FetchPaymentHandler())->handle(['payment' => $paymentDataObject], $data);

        $this->paymentMock->method('getAdditionalData')->willReturn('{"notificationId":"P-194343676940"}');
        $this->paymentMock->method('getAdditionalInformation')->willReturnCallback(
            function ($key = null) {
                return $key === null ? $this->paymentInformation : ($this->paymentInformation[$key] ?? null);
            }
        );
    }

    /**
     * @param AdapterInterface $connection
     *
     * @return OrderResource|MockObject
     */
    private function createOrderResourceMock($connection)
    {
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->method('getConnection')->willReturn($connection);
        $orderResource->method('getMainTable')->willReturn('prefix_sales_order');
        $orderResource->method('getTable')->willReturnCallback(function ($table) {
            return 'prefix_'.$table;
        });

        return $orderResource;
    }

    /**
     * @param Payment $payment
     *
     * @return Order|MockObject
     */
    private function createOrderMock($payment)
    {
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(
                ['load', 'getId', 'getPayment', 'getState', 'getStatus', 'setState', 'setStatus', 'getIncrementId']
            )
            ->getMock();
        $order->method('getId')->willReturn(10);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getIncrementId')->willReturn('000000010');

        return $order;
    }
}
