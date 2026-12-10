<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Observer;

use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\ResourceModel\Order\Payment\Transaction\Collection as TransactionCollection;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction;
use MercadoPago\AdbPayment\Model\Console\Command\Adminstrative\PaymentExpiration;
use MercadoPago\AdbPayment\Observer\OrderCancelAfterObserver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class OrderCancelAfterObserverTest extends TestCase
{
    private const PREFERENCE_ID = '123456-pref';

    /**
     * @var PaymentExpiration|MockObject
     */
    private $paymentExpirationMock;

    /**
     * @var Payment|MockObject
     */
    private $paymentMock;

    /**
     * @var Order|MockObject
     */
    private $orderMock;

    /**
     * Data set on the order.
     *
     * @var array
     */
    private $orderData = [];

    /**
     * @var string|null
     */
    private $orderTransactionId = self::PREFERENCE_ID;

    /**
     * @var OrderCancelAfterObserver
     */
    private $observer;

    protected function setUp(): void
    {
        $this->orderData = [];
        $this->orderTransactionId = self::PREFERENCE_ID;

        $searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        $searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $searchCriteriaBuilder->method('create')->willReturn($this->createMock(SearchCriteria::class));

        $transactions = $this->createMock(TransactionRepositoryInterface::class);
        $transactions->method('getList')->willReturnCallback(function () {
            $result = $this->createMock(TransactionCollection::class);
            $result->method('getFirstItem')->willReturn(new DataObject(['txn_id' => $this->orderTransactionId]));

            return $result;
        });

        $this->paymentExpirationMock = $this->createMock(PaymentExpiration::class);
        $this->paymentMock = $this->createMock(Payment::class);
        $this->paymentMock->method('getOrder')->willReturnCallback(function () {
            return $this->orderMock;
        });

        $this->orderMock = $this->createMock(Order::class);
        $this->orderMock->method('getPayment')->willReturn($this->paymentMock);
        $this->orderMock->method('getId')->willReturn(7);
        $this->orderMock->method('getStoreId')->willReturn(3);
        $this->orderMock->method('getBaseGrandTotal')->willReturn(50.0);
        $this->orderMock->method('getData')->willReturnCallback(function ($key) {
            return isset($this->orderData[$key]) ? $this->orderData[$key] : null;
        });
        $this->orderMock->method('setData')->willReturnCallback(function ($key, $value) {
            $this->orderData[$key] = $value;

            return $this->orderMock;
        });

        $this->observer = new OrderCancelAfterObserver(
            $searchCriteriaBuilder,
            $transactions,
            $this->paymentExpirationMock
        );
    }

    private function execute(): void
    {
        $event = new Event(['order' => $this->orderMock]);
        $this->observer->execute(new Observer(['event' => $event]));
    }

    public function testExpiresThePreferenceAndRecordsIt(): void
    {
        $this->paymentExpirationMock->expects($this->once())->method('expire')->with(self::PREFERENCE_ID, 3);
        $this->paymentMock->expects($this->once())->method('setTransactionId')->with(self::PREFERENCE_ID.'-expire');
        $this->paymentMock->expects($this->once())->method('addTransaction')->with(Transaction::TYPE_VOID);
        $this->paymentMock->expects($this->once())->method('save');
        $this->orderMock->expects($this->once())->method('save');

        $this->execute();

        $this->assertArrayNotHasKey(OrderCancelAfterObserver::PREFERENCE_TO_EXPIRE, $this->orderData);
    }

    public function testDeferredExpirationLeavesThePreferenceToTheCaller(): void
    {
        $this->orderData[OrderCancelAfterObserver::DEFER_PREFERENCE_EXPIRATION] = true;
        $this->paymentExpirationMock->expects($this->never())->method('expire');
        $this->paymentMock->expects($this->once())->method('addTransaction')->with(Transaction::TYPE_VOID);
        $this->orderMock->expects($this->once())->method('save');

        $this->execute();

        $this->assertSame(self::PREFERENCE_ID, $this->orderData[OrderCancelAfterObserver::PREFERENCE_TO_EXPIRE]);
    }

    public function testOrderWithoutPreferenceTransactionIsNotTouched(): void
    {
        $this->orderTransactionId = null;
        $this->orderData[OrderCancelAfterObserver::DEFER_PREFERENCE_EXPIRATION] = true;
        $this->paymentExpirationMock->expects($this->never())->method('expire');
        $this->paymentMock->expects($this->never())->method('addTransaction');
        $this->orderMock->expects($this->never())->method('save');

        $this->execute();

        $this->assertArrayNotHasKey(OrderCancelAfterObserver::PREFERENCE_TO_EXPIRE, $this->orderData);
    }
}
