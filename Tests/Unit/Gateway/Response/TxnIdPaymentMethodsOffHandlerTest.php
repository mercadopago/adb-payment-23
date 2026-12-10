<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Response;

use InvalidArgumentException;
use Magento\Framework\App\ErrorHandler;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction;
use MercadoPago\AdbPayment\Gateway\Config\ConfigPaymentMethodsOff;
use MercadoPago\AdbPayment\Gateway\Response\TxnIdPaymentMethodsOffHandler;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Response\OfflinePaymentResponseMock;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TxnIdPaymentMethodsOffHandlerTest extends TestCase
{
    /**
     * @var Order|MockObject
     */
    private $order;

    /**
     * @var Payment|MockObject
     */
    private $payment;

    /**
     * @var ConfigPaymentMethodsOff|MockObject
     */
    private $config;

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

        $this->order = $this->createMock(Order::class);
        $this->order->method('getStatus')->willReturn('pending');

        // The real Payment, except for the order and the transaction: additional information and flags are kept.
        $this->payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrder', 'addTransaction'])
            ->getMock();
        $this->payment->method('getOrder')->willReturn($this->order);

        $this->config = $this->createMock(ConfigPaymentMethodsOff::class);
        $this->config->method('getLineCode')->willReturn('LINE-CODE');
    }

    public function tearDown(): void
    {
        restore_error_handler();
        error_reporting($this->errorReporting);
    }

    private function handle(array $response): void
    {
        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getPayment')->willReturn($this->payment);

        (new TxnIdPaymentMethodsOffHandler($this->config))->handle(['payment' => $paymentDO], $response);
    }

    private function info(): array
    {
        return $this->payment->getAdditionalInformation();
    }

    /**
     * PSW-5145: the Boleto response has no transaction_details.financial_institution; reading it raised a
     * notice, the checkout failed and the payment was left at Mercado Pago without an order.
     */
    public function testBoletoWithoutFinancialInstitutionPlacesThePendingOrderWithTheTicket(): void
    {
        $this->config->expects($this->once())
            ->method('getLineCode')
            ->with(OfflinePaymentResponseMock::BARCODE);
        $this->payment->expects($this->once())->method('addTransaction')->with(Transaction::TYPE_AUTH);
        $this->order->expects($this->once())->method('setState')->with(Order::STATE_NEW);
        $this->order->expects($this->once())->method('setStatus')->with('pending');
        $this->order->expects($this->once())->method('addStatusHistoryComment');

        $this->handle(OfflinePaymentResponseMock::BOLETO);

        $info = $this->info();
        $this->assertSame(1000000001, $info['mp_payment_id']);
        $this->assertSame('pending', $info['mp_status']);
        $this->assertSame('pending_waiting_payment', $info['mp_status_detail']);
        $this->assertSame(OfflinePaymentResponseMock::BARCODE, $info['barcode']);
        $this->assertSame('2026-12-12T22:59:59.000-04:00', $info['date_of_expiration']);
        $this->assertSame(OfflinePaymentResponseMock::TICKET_URL, $info['external_resource_url']);
        $this->assertSame('1000000001', $info['verification_code']);
        $this->assertSame('LINE-CODE', $info['line_code']);
        $this->assertSame('The Line Code is', $info['message_line_code']);
        $this->assertSame('Will be approved within 2 business days.', $info['message_will_approved']);
        $this->assertArrayNotHasKey('financial_institution', $info);

        $this->assertSame(1000000001, $this->payment->getTransactionId());
        $this->assertTrue($this->payment->getIsTransactionPending());
        $this->assertFalse($this->payment->getIsTransactionClosed());
    }

    public function testBoletoWithoutBarcodeKeepsTheTicketLinkWithoutALineCode(): void
    {
        $response = OfflinePaymentResponseMock::BOLETO;
        unset($response['barcode']);
        $this->config->expects($this->never())->method('getLineCode');

        $this->handle($response);

        $info = $this->info();
        $this->assertArrayNotHasKey('barcode', $info);
        $this->assertArrayNotHasKey('line_code', $info);
        $this->assertSame(OfflinePaymentResponseMock::TICKET_URL, $info['external_resource_url']);
    }

    public function testPecUsesTheFinancialInstitutionAsThePartnershipCode(): void
    {
        $response = $this->pec();
        $response['transaction_details']['financial_institution'] = '1234';

        $this->handle($response);

        $info = $this->info();
        $this->assertSame('1234', $info['financial_institution']);
        $this->assertSame('1234', $info['line_code']);
        $this->assertSame('Mercado Pago partnership code', $info['message_line_code']);
        $this->assertSame('Enter the ID Document you used in the purchase', $info['message_document']);
    }

    public function testPecWithoutFinancialInstitutionDoesNotFail(): void
    {
        $this->config->expects($this->never())->method('getLineCode');

        $this->handle($this->pec());

        $info = $this->info();
        $this->assertArrayNotHasKey('financial_institution', $info);
        $this->assertArrayNotHasKey('line_code', $info);
        $this->assertSame('Mercado Pago partnership code', $info['message_line_code']);
    }

    /**
     * A ticket of another site, with the optional fields and the metadata missing.
     */
    public function testResponseWithOnlyTheRequiredFieldsDoesNotFail(): void
    {
        $this->config->expects($this->never())->method('getLineCode');

        $this->handle([
            'id' => 1000000009,
            'status' => 'pending',
            'status_detail' => 'pending_waiting_payment',
            'payment_method_id' => 'oxxo',
        ]);

        $this->assertSame(
            [
                'mp_payment_id' => 1000000009,
                'mp_status' => 'pending',
                'mp_status_detail' => 'pending_waiting_payment',
                'message_info' => 'Generate the ticket and pay it wherever you want.',
            ],
            $this->info()
        );
        $this->assertSame(1000000009, $this->payment->getTransactionId());
    }

    public function testTransactionDetailsThatAreNotAnArrayAreIgnored(): void
    {
        $response = OfflinePaymentResponseMock::BOLETO;
        $response['transaction_details'] = null;

        $this->handle($response);

        $info = $this->info();
        $this->assertArrayNotHasKey('external_resource_url', $info);
        $this->assertArrayNotHasKey('verification_code', $info);
        $this->assertSame('LINE-CODE', $info['line_code']);
    }

    public function testRequiresThePaymentDataObject(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new TxnIdPaymentMethodsOffHandler($this->config))->handle([], OfflinePaymentResponseMock::BOLETO);
    }

    private function pec(): array
    {
        $response = OfflinePaymentResponseMock::BOLETO;
        $response['payment_method_id'] = 'pec';
        unset($response['barcode'], $response['transaction_details']['barcode']);

        return $response;
    }
}
