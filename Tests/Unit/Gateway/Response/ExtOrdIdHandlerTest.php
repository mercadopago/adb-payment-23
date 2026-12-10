<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Response;

use InvalidArgumentException;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Gateway\Response\ExtOrdIdHandler;
use PHPUnit\Framework\TestCase;

class ExtOrdIdHandlerTest extends TestCase
{
    private function handle($saved, bool $isTestToken, bool $expectSave): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(3);
        $order->expects($this->once())->method('setExtOrderId')->with('pref-1');

        $payment = $this->getMockBuilder(\stdClass::class)
            ->addMethods(['getOrder', 'getAdditionalInformation', 'setAdditionalInformation'])
            ->getMock();
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getAdditionalInformation')->with(Config::PAYMENT_IS_TEST)->willReturn($saved);
        $payment->expects($expectSave ? $this->once() : $this->never())
            ->method('setAdditionalInformation')
            ->with(Config::PAYMENT_IS_TEST, $isTestToken);

        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getPayment')->willReturn($payment);

        $config = $this->createMock(Config::class);
        $config->method('isTestToken')->with(3)->willReturn($isTestToken);

        (new ExtOrdIdHandler($config))->handle(['payment' => $paymentDO], ['id' => 'pref-1']);
    }

    public function testSavesTheCredentialEnvironmentWithThePreference(): void
    {
        $this->handle(null, true, true);
    }

    public function testSavesProductionEnvironment(): void
    {
        $this->handle(null, false, true);
    }

    public function testKeepsTheEnvironmentAlreadySaved(): void
    {
        $this->handle(false, true, false);
    }

    public function testRequiresThePaymentDataObject(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ExtOrdIdHandler($this->createMock(Config::class)))->handle([], ['id' => 'pref-1']);
    }
}
