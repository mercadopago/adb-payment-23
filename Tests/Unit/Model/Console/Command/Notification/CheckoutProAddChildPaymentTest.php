<?php

namespace Tests\Unit\Model\Console\Command\Notification;

use Exception;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use MercadoPago\AdbPayment\Model\Console\Command\Notification\CheckoutProAddChildPayment;
use PHPUnit\Framework\TestCase;

/**
 * CheckoutProAddChildPayment::addFromNotification() (webhooks) against add() (console command).
 */
class CheckoutProAddChildPaymentTest extends TestCase
{
    /**
     * Review #42 (P2): the webhook path throws the failed update; the order is saved only once, with the
     * child transaction, before the update.
     */
    public function testAddFromNotificationThrowsAFailedUpdate()
    {
        $failure = new Exception('Read timed out');
        $order = $this->order($failure);
        $order->expects($this->once())->method('save');

        try {
            (new CheckoutProAddChildPayment($this->createMock(Logger::class), $order))->addFromNotification(10, 'C-1');
            $this->fail('The failed update was not thrown.');
        } catch (Exception $exc) {
            $this->assertSame($failure, $exc);
        }
    }

    /**
     * The console command keeps its behavior: the failure is printed, not thrown, also after a webhook
     * failure in the same instance, and the order is saved again after it.
     */
    public function testAddStillOnlyPrintsAFailedUpdate()
    {
        $order = $this->order(new Exception('Read timed out'));
        $addChild = new CheckoutProAddChildPayment($this->createMock(Logger::class), $order);

        try {
            $addChild->addFromNotification(10, 'C-1');
        } catch (Exception $exc) {
            $this->assertSame('Read timed out', $exc->getMessage());
        }

        $order->expects($this->exactly(2))->method('save');
        $addChild->add(10, 'C-1');
    }

    /**
     * @param Exception $updateFailure
     *
     * @return Order|\PHPUnit\Framework\MockObject\MockObject
     */
    private function order(Exception $updateFailure)
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('update')->willThrowException($updateFailure);

        $order = $this->createMock(Order::class);
        $order->method('load')->willReturnSelf();
        $order->method('getPayment')->willReturn($payment);
        $order->method('getState')->willReturn(Order::STATE_NEW);

        return $order;
    }
}
