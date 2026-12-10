<?php

namespace Tests\Unit\Console\Command\Notification;

use Magento\Framework\App\State;
use MercadoPago\AdbPayment\Console\Command\Notification\FetchOrderStatus;
use MercadoPago\AdbPayment\Model\Console\Command\Notification\FetchStatus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class FetchOrderStatusTest extends TestCase
{
    /**
     * @dataProvider reconcileResultProvider
     *
     * @param string $reconciled
     * @param int    $exitCode
     */
    public function testReconcilesTheOrderAndReturnsTheResultAsTheExitCode($reconciled, $exitCode)
    {
        $state = $this->createMock(State::class);
        $state->expects($this->once())->method('setAreaCode')->with('adminhtml');

        $fetchStatus = $this->createMock(FetchStatus::class);
        $fetchStatus->expects($this->once())->method('setOutput');
        $fetchStatus->expects($this->once())->method('reconcile')->with('10')->willReturn($reconciled);

        $tester = new CommandTester(new FetchOrderStatus($state, $fetchStatus));

        $this->assertSame($exitCode, $tester->execute(['order_id' => '10']));
    }

    /**
     * @return array
     */
    public function reconcileResultProvider()
    {
        return [
            'updated from Mercado Pago' => [FetchStatus::RESULT_UPDATED, 0],
            'payment unchanged'         => [FetchStatus::RESULT_UNCHANGED, 0],
            'no notification id'        => [FetchStatus::REASON_NO_NOTIFICATION_ID, 1],
            'failed update'             => [FetchStatus::REASON_UPDATE_FAILED, 1],
            'order changed meanwhile'   => [FetchStatus::REASON_ORDER_CHANGED, 1],
            'unknown notification'      => [FetchStatus::REASON_NOT_FOUND, 1],
        ];
    }
}
