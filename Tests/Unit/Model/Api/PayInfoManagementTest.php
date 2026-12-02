<?php

namespace Tests\Unit\Model\Api;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use MercadoPago\AdbPayment\Model\Api\PayInfoManagement;
use PHPUnit\Framework\TestCase;

class PayInfoManagementTest extends TestCase
{
    /**
     * Message thrown by the order repository for a nonexistent order.
     */
    public const NOT_FOUND_MESSAGE = "The entity that was requested doesn't exist. Verify the entity and try again.";

    /**
     * @var OrderRepositoryInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $orderRepositoryMock;

    /**
     * @var CheckoutSession|\PHPUnit\Framework\MockObject\MockObject
     */
    private $checkoutSessionMock;

    /**
     * @var UserContextInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $userContextMock;

    /**
     * @var PayInfoManagement
     */
    private $payInfoManagement;

    public function setUp(): void
    {
        $this->orderRepositoryMock = $this->createMock(OrderRepositoryInterface::class);
        $this->checkoutSessionMock = $this->getMockBuilder(CheckoutSession::class)
            ->disableOriginalConstructor()
            ->addMethods(['getLastOrderId'])
            ->getMock();
        $this->userContextMock = $this->createMock(UserContextInterface::class);

        $this->payInfoManagement = new PayInfoManagement(
            $this->orderRepositoryMock,
            $this->checkoutSessionMock,
            $this->userContextMock
        );
    }

    public function testReturnsPaymentInformationForLastOrderOfCheckoutSession()
    {
        $this->mockLastOrderId('10');
        $this->mockGuest();

        $this->orderRepositoryMock->expects($this->once())
            ->method('get')
            ->with(10)
            ->willReturn($this->createOrderMock(null));

        $this->assertEquals(
            ['data' => ['id' => 'pref-123', 'init_point' => 'https://mp.test/init']],
            $this->payInfoManagement->paymentInformation('10')
        );
    }

    public function testReturnsPaymentInformationForOrderOfAuthenticatedCustomer()
    {
        $this->mockLastOrderId(null);
        $this->mockCustomer(5);

        $this->orderRepositoryMock->expects($this->once())
            ->method('get')
            ->with(10)
            ->willReturn($this->createOrderMock('5'));

        $this->assertEquals(
            ['data' => ['id' => 'pref-123', 'init_point' => 'https://mp.test/init']],
            $this->payInfoManagement->paymentInformation(10)
        );
    }

    public function testMatchesIntegerOrderIdWithStringSessionValue()
    {
        $this->mockLastOrderId('10');
        $this->mockGuest();

        $this->orderRepositoryMock->expects($this->once())
            ->method('get')
            ->with(10)
            ->willReturn($this->createOrderMock(null));

        $this->assertArrayHasKey('data', $this->payInfoManagement->paymentInformation(10));
    }

    public function testMatchesStringOrderIdWithIntegerSessionValue()
    {
        $this->mockLastOrderId(10);
        $this->mockGuest();

        $this->orderRepositoryMock->expects($this->once())
            ->method('get')
            ->with(10)
            ->willReturn($this->createOrderMock(null));

        $this->assertArrayHasKey('data', $this->payInfoManagement->paymentInformation('10'));
    }

    public function testDoesNotTreatCustomerWithIdZeroAsOrderOwner()
    {
        $this->mockLastOrderId(null);
        $this->mockCustomer(0);

        $this->orderRepositoryMock->expects($this->never())->method('get');

        $this->expectException(NoSuchEntityException::class);
        $this->expectExceptionMessage(self::NOT_FOUND_MESSAGE);

        $this->payInfoManagement->paymentInformation(10);
    }

    /**
     * @dataProvider invalidOrderIdProvider
     *
     * @param mixed $orderId
     */
    public function testThrowsNotFoundForMalformedOrderIdMatchingSession($orderId)
    {
        $this->mockLastOrderId('10');
        $this->mockCustomer(5);

        $this->orderRepositoryMock->expects($this->never())->method('get');

        $this->expectException(NoSuchEntityException::class);
        $this->expectExceptionMessage(self::NOT_FOUND_MESSAGE);

        $this->payInfoManagement->paymentInformation($orderId);
    }

    /**
     * @return array
     */
    public function invalidOrderIdProvider()
    {
        return [
            'negative'     => [-10],
            'with suffix'  => ['10abc'],
            'decimal'      => ['10.0'],
            'empty string' => [''],
            'null'         => [null],
        ];
    }

    public function testReturnsEmptyInformationForOtherPaymentMethods()
    {
        $this->mockLastOrderId('10');
        $this->mockGuest();

        $this->orderRepositoryMock->method('get')
            ->willReturn($this->createOrderMock(null, 'mercadopago_adbpayment_cc'));

        $this->assertSame([], $this->payInfoManagement->paymentInformation(10));
    }

    public function testThrowsNotFoundForOrderOfAnotherCustomer()
    {
        $this->mockLastOrderId('99');
        $this->mockCustomer(5);

        $this->orderRepositoryMock->method('get')
            ->with(10)
            ->willReturn($this->createOrderMock('7'));

        $this->expectException(NoSuchEntityException::class);
        $this->expectExceptionMessage(self::NOT_FOUND_MESSAGE);

        $this->payInfoManagement->paymentInformation(10);
    }

    public function testThrowsNotFoundForGuestOrderRequestedByCustomer()
    {
        $this->mockLastOrderId(null);
        $this->mockCustomer(5);

        $this->orderRepositoryMock->method('get')
            ->willReturn($this->createOrderMock(null));

        $this->expectException(NoSuchEntityException::class);
        $this->expectExceptionMessage(self::NOT_FOUND_MESSAGE);

        $this->payInfoManagement->paymentInformation(10);
    }

    public function testThrowsNotFoundWithoutLoadingOrderForAnonymousRequester()
    {
        $this->mockLastOrderId('99');
        $this->mockGuest();

        $this->orderRepositoryMock->expects($this->never())->method('get');

        $this->expectException(NoSuchEntityException::class);
        $this->expectExceptionMessage(self::NOT_FOUND_MESSAGE);

        $this->payInfoManagement->paymentInformation(10);
    }

    public function testDoesNotTreatNonCustomerUserAsOrderOwner()
    {
        $this->mockLastOrderId(null);
        $this->userContextMock->method('getUserType')
            ->willReturn(UserContextInterface::USER_TYPE_INTEGRATION);
        $this->userContextMock->method('getUserId')->willReturn(5);

        $this->orderRepositoryMock->expects($this->never())->method('get');

        $this->expectException(NoSuchEntityException::class);
        $this->expectExceptionMessage(self::NOT_FOUND_MESSAGE);

        $this->payInfoManagement->paymentInformation(10);
    }

    public function testThrowsNotFoundForInvalidOrderId()
    {
        $this->mockLastOrderId(null);
        $this->mockGuest();

        $this->orderRepositoryMock->expects($this->never())->method('get');

        $this->expectException(NoSuchEntityException::class);
        $this->expectExceptionMessage(self::NOT_FOUND_MESSAGE);

        $this->payInfoManagement->paymentInformation(0);
    }

    public function testThrowsNotFoundForMissingOrder()
    {
        $this->mockLastOrderId(null);
        $this->mockCustomer(5);

        $this->orderRepositoryMock->method('get')
            ->with(10)
            ->willThrowException(new NoSuchEntityException(
                __("The entity that was requested doesn't exist. Verify the entity and try again.")
            ));

        $this->expectException(NoSuchEntityException::class);
        $this->expectExceptionMessage(self::NOT_FOUND_MESSAGE);

        $this->payInfoManagement->paymentInformation(10);
    }

    /**
     * @dataProvider coreAuthorizationExceptionProvider
     *
     * @param int|null $loadedOrderId
     */
    public function testHidesCoreAuthorizationMessageForUnavailableOrder($loadedOrderId)
    {
        $this->mockLastOrderId(null);
        $this->mockCustomer(5);

        // Magento\Sales\Model\ResourceModel\Order\Plugin\Authorization::afterLoad() rejects an
        // order of another customer (and a missing one) with its own message.
        $this->orderRepositoryMock->method('get')
            ->with(14)
            ->willThrowException(NoSuchEntityException::singleField('orderId', $loadedOrderId));

        try {
            $this->payInfoManagement->paymentInformation(14);
            $this->fail('NoSuchEntityException expected.');
        } catch (NoSuchEntityException $e) {
            $this->assertSame(self::NOT_FOUND_MESSAGE, $e->getMessage());
            $this->assertSame([], $e->getParameters());
        }
    }

    /**
     * @return array
     */
    public function coreAuthorizationExceptionProvider()
    {
        return [
            'order of another customer' => [14],
            'missing order'             => [null],
        ];
    }

    /**
     * @param string|null $orderId
     */
    private function mockLastOrderId($orderId)
    {
        $this->checkoutSessionMock->method('getLastOrderId')->willReturn($orderId);
    }

    private function mockGuest()
    {
        $this->userContextMock->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_GUEST);
        $this->userContextMock->method('getUserId')->willReturn(null);
    }

    /**
     * @param int $customerId
     */
    private function mockCustomer($customerId)
    {
        $this->userContextMock->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->userContextMock->method('getUserId')->willReturn($customerId);
    }

    /**
     * @param string|null $customerId
     * @param string      $method
     *
     * @return OrderInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private function createOrderMock($customerId, $method = 'mercadopago_adbpayment_checkout_pro')
    {
        $paymentMock = $this->createMock(OrderPaymentInterface::class);
        $paymentMock->method('getMethod')->willReturn($method);
        $paymentMock->method('getAdditionalInformation')->willReturnMap([
            ['id', 'pref-123'],
            ['init_point', 'https://mp.test/init'],
        ]);

        $orderMock = $this->createMock(OrderInterface::class);
        $orderMock->method('getCustomerId')->willReturn($customerId);
        $orderMock->method('getPayment')->willReturn($paymentMock);

        return $orderMock;
    }
}
