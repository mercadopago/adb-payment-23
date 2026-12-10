<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Model\MPApi;

use Magento\Framework\Serialize\Serializer\Json;
use MercadoPago\AdbPayment\Gateway\Http\LogSanitizer;
use MercadoPago\AdbPayment\Model\MPApi\PaymentGet;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Http\LoggedHttpClientTrait;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5146: the payment lookup logs the payment without the buyer data.
 */
class PaymentGetTest extends TestCase
{
    use LoggedHttpClientTrait;

    public function testLogsThePaymentWithoutBuyerData()
    {
        $paymentGet = new PaymentGet(
            $this->gatewayConfig(),
            $this->httpClientFactoryAnswering((string) json_encode($this->paymentData())),
            new Json(),
            $this->capturingLogger(),
            new LogSanitizer()
        );

        $data = $paymentGet->get('123456789', '1');

        $this->assertSame('buyer@example.com', $data['payer']['email']);
        $this->assertSame(['https://api.mercadopago.com/v1/payments/123456789'], $this->calledUris);
        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(['"id":123456789', '"status":"approved"', '"status_detail":"accredited"']);
    }

    public function testThrowsWhenTheApiAnswersAnError()
    {
        $paymentGet = new PaymentGet(
            $this->gatewayConfig(),
            $this->httpClientFactoryAnswering('{"message":"not found"}', 404),
            new Json(),
            $this->capturingLogger(),
            new LogSanitizer()
        );

        $this->expectException(\Exception::class);

        $paymentGet->get('123456789', '1');
    }
}
