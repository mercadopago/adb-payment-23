<?php

namespace Tests\Unit\Model\Console\Command\Notification;

use Error;
use Exception;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Controller\NotificationControllerTrait;
use PHPUnit\Framework\TestCase;

/**
 * FetchStatus::fetchFromNotification() (webhooks) against FetchStatus::fetch() (crons, console command).
 */
class FetchStatusNotificationTest extends TestCase
{
    use NotificationControllerTrait;

    /**
     * Review #42 (P2): the webhook path throws the failed payment update and saves nothing.
     */
    public function testFetchFromNotificationThrowsAFailedUpdateWithoutSavingTheOrder()
    {
        $failure = new Exception('Read timed out');
        $order = $this->orderFetchedByARealFetchStatus($failure);
        $order->expects($this->never())->method('save');
        $fetchStatus = $this->createFetchStatus($order);

        try {
            $fetchStatus->fetchFromNotification(10, 'P-1');
            $this->fail('The failed update was not thrown.');
        } catch (Exception $exc) {
            $this->assertSame($failure, $exc);
        }
    }

    /**
     * PSW-5144: a PHP Error of the update is thrown unchanged too (the controller answers 500 php_error and
     * Mercado Pago sends the notification again), and nothing is saved.
     */
    public function testFetchFromNotificationThrowsAPhpErrorOfTheUpdateWithoutSavingTheOrder()
    {
        $failure = new Error('Call to undefined function MercadoPago\AdbPayment\Gateway\Response\_()');
        $order = $this->orderFetchedByARealFetchStatus($failure);
        $order->expects($this->never())->method('save');
        $fetchStatus = $this->createFetchStatus($order);

        try {
            $fetchStatus->fetchFromNotification(10, 'P-1');
            $this->fail('The PHP error was not thrown.');
        } catch (Error $exc) {
            $this->assertSame($failure, $exc);
        }
    }

    public function testFetchFromNotificationSavesTheOrderAfterTheUpdate()
    {
        $order = $this->orderFetchedByARealFetchStatus();
        $order->expects($this->once())->method('save');

        $this->assertSame($order, $this->createFetchStatus($order)->fetchFromNotification(10, 'P-1'));
    }

    /**
     * The crons and the console command keep their behavior: the failure is printed, not thrown, also
     * after a webhook failure in the same instance.
     */
    public function testFetchStillOnlyPrintsAFailedUpdate()
    {
        $payment = $this->createMock(Payment::class);
        $payment->expects($this->exactly(2))->method('update')->willThrowException(new Exception('Read timed out'));
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(10);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getState')->willReturn(Order::STATE_NEW);
        $fetchStatus = $this->createFetchStatus($order);

        try {
            $fetchStatus->fetchFromNotification(10, 'P-1');
            $this->fail('The failed update was not thrown.');
        } catch (Exception $exc) {
            $this->assertSame('Read timed out', $exc->getMessage());
        }

        // Saved by fetch() only, the cron path: the order is saved as before this change.
        $order->expects($this->once())->method('save');

        $this->assertSame($order, $fetchStatus->fetch(10, 'P-1'));
    }
}
