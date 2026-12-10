<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Response;

use Magento\Framework\App\ErrorHandler;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use MercadoPago\AdbPayment\Gateway\Response\TxnIdPixHandler;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Response\OfflinePaymentResponseMock;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5145: optional fields of the Pix response are read without raising a notice.
 */
class TxnIdPixHandlerTest extends TestCase
{
    /**
     * @var Payment|MockObject
     */
    private $payment;

    /**
     * @var int
     */
    private $errorReporting;

    public function setUp(): void
    {
        // As in the store (app/bootstrap.php): every error is reported, and Magento's error handler turns a
        // notice (an undefined index) into an exception.
        $this->errorReporting = error_reporting(E_ALL);
        set_error_handler([new ErrorHandler(), 'handler']);

        $order = $this->createMock(Order::class);
        $order->method('getStatus')->willReturn('pending');

        $this->payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrder', 'addTransaction'])
            ->getMock();
        $this->payment->method('getOrder')->willReturn($order);
    }

    public function tearDown(): void
    {
        restore_error_handler();
        error_reporting($this->errorReporting);
    }

    private function handle($handler, array $response): array
    {
        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getPayment')->willReturn($this->payment);

        $handler->handle(['payment' => $paymentDO], $response);

        return $this->payment->getAdditionalInformation();
    }

    public function testPixSavesTheQrCode(): void
    {
        $info = $this->handle(new TxnIdPixHandler(), OfflinePaymentResponseMock::PIX);

        $data = OfflinePaymentResponseMock::PIX['point_of_interaction']['transaction_data'];
        $this->assertSame(1000000002, $info['mp_payment_id']);
        $this->assertSame('pending_waiting_transfer', $info['mp_status_detail']);
        $this->assertSame('2026-12-10T22:59:59.000-04:00', $info['date_of_expiration']);
        $this->assertSame($data['qr_code'], $info['qr_code']);
        $this->assertSame($data['qr_code_base64'], $info['qr_code_base64']);
        $this->assertSame($data['ticket_url'], $info['ticket_url']);
    }

    public function testPixWithoutTransactionDataDoesNotFail(): void
    {
        $response = OfflinePaymentResponseMock::PIX;
        $response['point_of_interaction']['transaction_data'] = null;

        $info = $this->handle(new TxnIdPixHandler(), $response);

        $this->assertSame(1000000002, $info['mp_payment_id']);
        $this->assertArrayNotHasKey('qr_code', $info);
        $this->assertSame(1000000002, $this->payment->getTransactionId());
    }
}
