<?php

namespace Tests\Unit\Gateway\Request;

use InvalidArgumentException;
use Magento\Payment\Gateway\Data\OrderAdapterInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Model\InfoInterface;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Gateway\Config\ConfigTwoCc;
use MercadoPago\AdbPayment\Gateway\Request\TwoCcVaultPaymentDataRequest;
use MercadoPago\AdbPayment\Gateway\SubjectReader;
use PHPUnit\Framework\TestCase;

class TwoCcVaultPaymentDataRequestTest extends TestCase
{
    /**
     * @var TwoCcVaultPaymentDataRequest
     */
    private $request;

    public function setUp(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getStatementDescriptor')->with(3)->willReturn('MY STORE');

        $configTwoCc = $this->createMock(ConfigTwoCc::class);
        $configTwoCc->method('hasCapture')->with(3)->willReturn(true);

        $this->request = new TwoCcVaultPaymentDataRequest(
            $this->createMock(SubjectReader::class),
            $config,
            $configTwoCc
        );
    }

    public function testBuildsCardPaymentData()
    {
        $result = $this->request->build($this->buildSubject([
            'card_installments' => '6',
            'card_type'         => 'VISA',
            'card_number_token' => 'token-123',
        ]));

        $this->assertSame(
            [
                TwoCcVaultPaymentDataRequest::INSTALLMENTS      => 6,
                TwoCcVaultPaymentDataRequest::PAYMENT_METHOD_ID => 'visa',
                TwoCcVaultPaymentDataRequest::SOFT_DESCRIPTOR   => 'MY STORE',
                TwoCcVaultPaymentDataRequest::BINARY_MODE       => true,
                TwoCcVaultPaymentDataRequest::TOKEN             => 'token-123',
                TwoCcVaultPaymentDataRequest::CAPTURE           => true,
            ],
            $result
        );
    }

    public function testDefaultsToOneInstallment()
    {
        $result = $this->request->build($this->buildSubject([
            'card_type'         => 'master',
            'card_number_token' => 'token-456',
        ]));

        $this->assertSame(1, $result[TwoCcVaultPaymentDataRequest::INSTALLMENTS]);
        $this->assertSame('master', $result[TwoCcVaultPaymentDataRequest::PAYMENT_METHOD_ID]);
    }

    public function testRequiresPaymentDataObject()
    {
        $this->expectException(InvalidArgumentException::class);

        $this->request->build([]);
    }

    /**
     * @param array $additionalInformation
     *
     * @return array
     */
    private function buildSubject(array $additionalInformation)
    {
        $payment = $this->createMock(InfoInterface::class);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            function ($key) use ($additionalInformation) {
                return $additionalInformation[$key] ?? null;
            }
        );

        $order = $this->createMock(OrderAdapterInterface::class);
        $order->method('getStoreId')->willReturn(3);

        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getPayment')->willReturn($payment);
        $paymentDO->method('getOrder')->willReturn($order);

        return ['payment' => $paymentDO];
    }
}
