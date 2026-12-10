<?php

namespace Tests\Unit\Model\Notification;

use Magento\Sales\Model\Order;
use MercadoPago\AdbPayment\Model\Notification\AppliedPaymentChecker;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Controller\NotificationControllerTrait;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5150: the comparison shared by the webhooks and the status reconciliation, against the additional information
 * the real FetchPaymentHandler saves.
 */
class AppliedPaymentCheckerTest extends TestCase
{
    use NotificationControllerTrait;

    public function testAPaymentWithTheSavedStatusAndPaymentsIsApplied()
    {
        $data = $this->pix('pending', 'pending_waiting_transfer');

        $this->assertTrue(
            (new AppliedPaymentChecker())->isApplied('pending', $this->order('new', 'pending', $data), $data)
        );
    }

    /**
     * @dataProvider notAppliedProvider
     */
    public function testNotApplied($mpStatus, $state, $status, array $saved, array $notified)
    {
        $this->assertFalse(
            (new AppliedPaymentChecker())->isApplied($mpStatus, $this->order($state, $status, $saved), $notified)
        );
    }

    public function notAppliedProvider()
    {
        $pending = $this->pix('pending', 'pending_waiting_transfer');
        $approved = $this->pix('approved', 'accredited');
        $nested = $pending;
        $nested['payments_details'][0]['total_amount'] = ['value' => 115];
        $noId = $pending;
        $noId['payments_details'][0]['id'] = '';
        $other = $pending;
        $other['status'] = 'approved';
        $notAList = $pending;
        $notAList['payments_details'] = ['not a payment'];

        return [
            'status not a string'          => [null, 'new', 'pending', $pending, $pending],
            'refunded'                     => ['refunded', 'processing', 'processing', $pending, $pending],
            'cancelled'                    => ['cancelled', 'new', 'pending', $pending, $pending],
            'rejected'                     => ['rejected', 'new', 'pending', $pending, $pending],
            'payment review'               => ['pending', 'payment_review', 'payment_review', $pending, $pending],
            'approved still to capture'    => ['approved', 'new', 'pending', $approved, $approved],
            'another status'               => ['pending', 'new', 'pending', $approved, $pending],
            'status of the data differs'   => ['pending', 'new', 'pending', $pending, $other],
            'without payments'             => ['pending', 'new', 'pending', $pending, ['status' => 'pending']],
            'a payment that is not a list' => ['pending', 'new', 'pending', $pending, $notAList],
            'an amount that is an array'   => ['pending', 'new', 'pending', $pending, $nested],
            'a payment without id'         => ['pending', 'new', 'pending', $pending, $noId],
        ];
    }

    /**
     * The handler saves more than the id, the status and the amounts: if only one of those other fields changes,
     * the update must run.
     *
     * @dataProvider changedFieldProvider
     */
    public function testAChangeInAnySavedFieldIsNotApplied(callable $change)
    {
        $saved = $this->pix('pending', 'pending_waiting_transfer');
        $saved['payments_details'][0]['payment_method_info']['date_of_expiration'] = '2026-12-11T23:59:59.000-04:00';
        $notified = $saved;
        $change($notified['payments_details'][0]);

        $this->assertFalse(
            (new AppliedPaymentChecker())->isApplied('pending', $this->order('new', 'pending', $saved), $notified)
        );
    }

    public function changedFieldProvider()
    {
        return [
            'the payment method'  => [function (&$payment) {
                $payment['payment_method_id'] = 'bolbradesco';
            }],
            'the last four digits' => [function (&$payment) {
                $payment['payment_method_info']['last_four_digits'] = '0366';
            }],
            'the installments'    => [function (&$payment) {
                $payment['payment_method_info']['installments'] = 3;
            }],
            'the expiration'      => [function (&$payment) {
                $payment['payment_method_info']['date_of_expiration'] = '2026-12-12T23:59:59.000-04:00';
            }],
            'the status detail'   => [function (&$payment) {
                $payment['status_detail'] = 'pending_review_manual';
            }],
        ];
    }

    public function testTheSameExtraFieldsAreApplied()
    {
        $data = $this->pix('pending', 'pending_waiting_transfer');
        $data['payments_details'][0]['payment_method_info']['date_of_expiration'] = '2026-12-11T23:59:59.000-04:00';
        $data['payments_details'][0]['payment_method_info']['installments'] = '1';

        $this->assertTrue(
            (new AppliedPaymentChecker())->isApplied('pending', $this->order('new', 'pending', $data), $data)
        );
    }

    public function testAnExpirationMissingInTheNotificationIsNotAChange()
    {
        $saved = $this->pix('pending', 'pending_waiting_transfer');
        $saved['payments_details'][0]['payment_method_info']['date_of_expiration'] = '2026-12-11T23:59:59.000-04:00';
        $notified = $this->pix('pending', 'pending_waiting_transfer');

        $this->assertTrue(
            (new AppliedPaymentChecker())->isApplied('pending', $this->order('new', 'pending', $saved), $notified)
        );
    }

    public function testAnOrderWithoutPaymentIsNotApplied()
    {
        $order = $this->createMock(Order::class);
        $order->method('getState')->willReturn('new');
        $data = $this->pix('pending', 'pending_waiting_transfer');

        $this->assertFalse((new AppliedPaymentChecker())->isApplied('pending', $order, $data));
        $this->assertFalse((new AppliedPaymentChecker())->isApplied('pending', null, $data));
    }

    public function testAmountsAreComparedAsNumbers()
    {
        $data = $this->pix('approved', 'accredited');
        $saved = $data;
        $saved['payments_details'][0]['total_amount'] = 115;
        $saved['payments_details'][0]['paid_amount'] = '115.00';

        $this->assertTrue(
            (new AppliedPaymentChecker())->isApplied(
                'approved',
                $this->order('processing', 'processing', $saved),
                $data
            )
        );
    }

    /**
     * @param string $state
     * @param string $status
     * @param array  $saved Notification data whose payment update the order already had.
     *
     * @return Order
     */
    private function order($state, $status, array $saved)
    {
        $order = $this->createMock(Order::class);
        $order->method('getState')->willReturn($state);
        $order->method('getStatus')->willReturn($status);
        $order->method('getPayment')->willReturn($this->paymentAppliedFrom($saved));

        return $order;
    }

    /**
     * @param string $status
     * @param string $statusDetail
     *
     * @return array
     */
    private function pix($status, $statusDetail)
    {
        return [
            'status'           => $status,
            'payments_details' => $this->notifiedPayments($status, $statusDetail),
        ];
    }
}
