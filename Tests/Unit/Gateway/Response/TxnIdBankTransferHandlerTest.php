<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Response;

use Magento\Framework\App\ErrorHandler;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use MercadoPago\AdbPayment\Gateway\Response\TxnIdBankTransferHandler;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Response\OfflinePaymentResponseMock;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5145: optional fields of the PSE and Webpay responses are read without raising a notice.
 */
class TxnIdBankTransferHandlerTest extends TestCase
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

    public function testPseSavesTheFinancialInstitutionAndTheBankLink(): void
    {
        $info = $this->handle(new TxnIdBankTransferHandler(), OfflinePaymentResponseMock::PSE);

        $this->assertSame(1000000003, $info['mp_payment_id']);
        $this->assertSame('pending', $info['mp_status']);
        $this->assertSame('1007', $info['financial_institution']);
        $this->assertSame(
            'https://www.mercadopago.com.co/sandbox/payments/1000000003/pse',
            $info['external_resource_url']
        );
        $this->assertSame(1000000003, $this->payment->getTransactionId());
    }

    public function testBankTransferWithoutFinancialInstitutionKeepsTheBankChosenInTheCheckout(): void
    {
        $this->payment->setAdditionalInformation('financial_institution', '1051');
        $response = OfflinePaymentResponseMock::PSE;
        unset($response['transaction_details']['financial_institution'], $response['date_of_expiration']);

        $info = $this->handle(new TxnIdBankTransferHandler(), $response);

        $this->assertSame('1051', $info['financial_institution']);
        $this->assertArrayNotHasKey('date_of_expiration', $info);
    }

    public function testBankTransferWithOnlyTheRequiredFieldsDoesNotFail(): void
    {
        $info = $this->handle(new TxnIdBankTransferHandler(), ['id' => 1000000004, 'barcode' => ['content' => '1']]);

        $this->assertSame(['mp_payment_id' => 1000000004, 'barcode' => '1'], $info);
    }
}
