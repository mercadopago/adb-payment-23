<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Response;

use InvalidArgumentException;
use Magento\Framework\Phrase;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use MercadoPago\AdbPayment\Gateway\Response\FetchPaymentHandler;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class FetchPaymentHandlerTest extends TestCase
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
     * @var FetchPaymentHandler
     */
    private $handler;

    public function setUp(): void
    {
        $this->order = $this->createMock(Order::class);
        $this->order->method('getGrandTotal')->willReturn('115.0000');
        $this->order->method('getBaseGrandTotal')->willReturn('115.0000');

        // The real Payment, except for the order and the notifications: additional information and flags are kept.
        $this->payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrder', 'registerCaptureNotification', 'registerVoidNotification'])
            ->getMock();
        $this->payment->method('getOrder')->willReturn($this->order);

        $this->handler = new FetchPaymentHandler();
    }

    /**
     * PSW-5144: the invoice comment used the gettext _(), a fatal Error on a PHP without ext-gettext (as the
     * php:7.4 images), so every approved fetch with total_paid failed before the capture.
     */
    public function testApprovedWithTotalPaidCreatesTheInvoiceWithAMagentoPhrase()
    {
        $this->order->method('getStatus')->willReturn('pending');
        $invoice = $this->createMock(Invoice::class);
        $invoice->method('register')->willReturnSelf();
        $invoice->expects($this->once())->method('setBaseGrandTotal')->with(115);
        $invoice->expects($this->once())->method('setGrandTotal')->with(115);
        $invoice->expects($this->once())
            ->method('addComment')
            ->with($this->callback(function ($comment) {
                return $comment instanceof Phrase
                    && (string) $comment === 'Captured by collector from Mercado Pago API';
            }));
        $this->order->expects($this->once())->method('prepareInvoice')->willReturn($invoice);
        $this->order->expects($this->once())->method('addRelatedObject')->with($invoice);
        $this->payment->expects($this->once())->method('registerCaptureNotification')->with(115, true);
        $this->payment->expects($this->never())->method('registerVoidNotification');

        $this->handle($this->response('approved', ['total_paid' => 115]));

        $this->assertSame($invoice, $this->payment->getCreatedInvoice());
        $this->assertTrue($this->payment->getIsTransactionApproved());
        $this->assertFalse($this->payment->getIsTransactionDenied());
        $this->assertTrue($this->payment->getIsTransactionClosed());
        $this->assertSame(115, $this->payment->getAmountAuthorized());
        $this->assertPaymentDetails();
    }

    public function testApprovedWithoutTotalPaidCapturesTheGrandTotalWithoutAnInvoiceOfItsOwn()
    {
        $this->order->method('getStatus')->willReturn('payment_review');
        $this->order->expects($this->never())->method('prepareInvoice');
        $this->payment->expects($this->once())->method('registerCaptureNotification')->with('115.0000', true);

        $this->handle($this->response('approved'));

        $this->assertTrue($this->payment->getIsTransactionApproved());
        $this->assertSame('115.0000', $this->payment->getAmountAuthorized());
        $this->assertPaymentDetails();
    }

    public function testApprovedForAnOrderAlreadyProcessedOnlyUpdatesThePaymentDetails()
    {
        $this->order->method('getStatus')->willReturn('processing');
        $this->order->expects($this->never())->method('prepareInvoice');
        $this->payment->expects($this->never())->method('registerCaptureNotification');

        $this->handle($this->response('approved', ['total_paid' => 115]));

        $this->assertNull($this->payment->getIsTransactionApproved());
        $this->assertPaymentDetails();
    }

    /**
     * PSW-5148: a payment approved on a preference that was not expired, after the order was canceled. The canceled order is not invoiced, and the approved payment is recorded on it.
     */
    public function testApprovedForACanceledOrderIsRecordedWithoutInvoicingIt()
    {
        $this->order->method('getStatus')->willReturn(Order::STATE_CANCELED);
        $this->order->expects($this->never())->method('prepareInvoice');
        $this->payment->expects($this->never())->method('registerCaptureNotification');
        $this->payment->expects($this->never())->method('registerVoidNotification');

        $this->handle($this->response('approved', ['total_paid' => 115]));

        $this->assertNull($this->payment->getIsTransactionApproved());
        $this->assertPaymentDetails();
    }

    /**
     * @dataProvider deniedStatuses
     */
    public function testCancelledOrRejectedRegistersTheVoid(string $status)
    {
        $this->order->method('getStatus')->willReturn('pending');
        $this->payment->expects($this->never())->method('registerCaptureNotification');
        $this->payment->expects($this->once())->method('registerVoidNotification')->with('115.0000');

        $this->handle($this->response($status, [], ['status' => $status, 'status_detail' => 'expired']));

        $this->assertEquals(__('Order Canceled.'), $this->payment->getPreparedMessage());
        $this->assertFalse($this->payment->getIsTransactionApproved());
        $this->assertTrue($this->payment->getIsTransactionDenied());
        $this->assertFalse($this->payment->getIsTransactionPending());
        $this->assertSame('115.0000', $this->payment->getAmountCanceled());
        $this->assertSame('115.0000', $this->payment->getBaseAmountCanceled());
        $this->assertSame($status, $this->payment->getAdditionalInformation('mp_status'));
        $this->assertSame('expired', $this->payment->getAdditionalInformation('mp_status_detail'));
    }

    public function deniedStatuses(): array
    {
        return [
            'cancelled' => ['cancelled'],
            'rejected'  => ['rejected'],
        ];
    }

    public function testRefundedUpdatesOnlyThePaymentsOfTheOrderAndKeepsTheirRefundedAmount()
    {
        $this->order->method('getStatus')->willReturn('processing');
        $this->payment->setAdditionalInformation('payment_0_id', 111);
        $this->payment->setAdditionalInformation('payment_0_refunded_amount', 50);
        $this->payment->expects($this->never())->method('registerCaptureNotification');
        $this->payment->expects($this->never())->method('registerVoidNotification');

        $response = $this->response('refunded');
        $response['payments_details'] = [
            $this->paymentDetail(['id' => 999, 'status' => 'refunded']),
            $this->paymentDetail(['id' => 111, 'status' => 'refunded', 'status_detail' => 'refunded']),
        ];

        $this->handle($response);

        $this->assertSame(111, $this->payment->getAdditionalInformation('payment_0_id'));
        $this->assertSame(50, $this->payment->getAdditionalInformation('payment_0_refunded_amount'));
        $this->assertSame('refunded', $this->payment->getAdditionalInformation('mp_0_status'));
        $this->assertNull($this->payment->getAdditionalInformation('payment_1_id'));
        $this->assertNull($this->payment->getAdditionalInformation('payment_index_list'));
        $this->assertSame('refunded', $this->payment->getAdditionalInformation('mp_status'));
    }

    public function testKeepsTheExpirationDateWhenMercadoPagoSendsIt()
    {
        $this->order->method('getStatus')->willReturn('pending');
        $detail = $this->paymentDetail(['status' => 'pending', 'status_detail' => 'pending_waiting_transfer']);
        $detail['payment_method_info']['date_of_expiration'] = '2026-12-10T23:59:59.000-04:00';

        $this->handle($this->response('pending', [], [], [$detail]));

        $this->assertSame(
            '2026-12-10T23:59:59.000-04:00',
            $this->payment->getAdditionalInformation('payment_0_expiration')
        );
        $this->assertSame('pending', $this->payment->getAdditionalInformation('mp_status'));
    }

    public function testAResponseWithoutStatusChangesNothing()
    {
        $this->payment->expects($this->never())->method('getOrder');

        $this->handle(['payments_details' => [$this->paymentDetail()]]);

        $this->assertNull($this->payment->getAdditionalInformation('mp_status'));
    }

    public function testRequiresThePaymentDataObject()
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler->handle([], $this->response('approved'));
    }

    private function assertPaymentDetails(): void
    {
        $this->assertSame(900000000001, $this->payment->getAdditionalInformation('payment_0_id'));
        $this->assertSame('visa', $this->payment->getAdditionalInformation('payment_0_type'));
        $this->assertSame('0000', $this->payment->getAdditionalInformation('payment_0_card_number'));
        $this->assertSame(1, $this->payment->getAdditionalInformation('payment_0_installments'));
        $this->assertSame(115, $this->payment->getAdditionalInformation('payment_0_total_amount'));
        $this->assertSame(115, $this->payment->getAdditionalInformation('payment_0_paid_amount'));
        $this->assertSame(0, $this->payment->getAdditionalInformation('payment_0_refunded_amount'));
        $this->assertSame('approved', $this->payment->getAdditionalInformation('mp_0_status'));
        $this->assertSame('accredited', $this->payment->getAdditionalInformation('mp_0_status_detail'));
        $this->assertSame('', $this->payment->getAdditionalInformation('payment_0_expiration'));
        $this->assertSame([0], $this->payment->getAdditionalInformation('payment_index_list'));
        $this->assertSame('approved', $this->payment->getAdditionalInformation('mp_status'));
        $this->assertSame('accredited', $this->payment->getAdditionalInformation('mp_status_detail'));
    }

    private function handle(array $response): void
    {
        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getPayment')->willReturn($this->payment);

        $this->handler->handle(['payment' => $paymentDO], $response);
    }

    /**
     * Shape of the /v1/asgard/notification responses: every field is sent, "" or 0 when not applicable.
     */
    private function response(string $status, array $fields = [], array $detail = [], array $details = null): array
    {
        return array_merge(
            [
                'notification_id'  => 'P-900000000001',
                'status'           => $status,
                'transaction_id'   => '900000000001',
                'payments_details' => $details ?? [$this->paymentDetail($detail)],
            ],
            $fields
        );
    }

    private function paymentDetail(array $fields = []): array
    {
        return array_merge(
            [
                'id'                  => 900000000001,
                'payment_method_id'   => 'visa',
                'payment_method_info' => [
                    'date_of_expiration' => '',
                    'last_four_digits'   => '0000',
                    'installments'       => 1,
                ],
                'payment_type_id'     => 'credit_card',
                'total_amount'        => 115,
                'paid_amount'         => 115,
                'status'              => 'approved',
                'status_detail'       => 'accredited',
            ],
            $fields
        );
    }
}
