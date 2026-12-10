<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Http\Client;

use Magento\Framework\Serialize\Serializer\Json;
use MercadoPago\AdbPayment\Gateway\Http\Client\RefundClientTwoCc;
use MercadoPago\AdbPayment\Gateway\Http\LogSanitizer;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Http\LoggedHttpClientTrait;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5146: the payment.log entry of a refund of two cards has no access token nor buyer data, and keeps the
 * refund ids and the status.
 */
class RefundClientTwoCcTest extends TestCase
{
    use LoggedHttpClientTrait;

    public function testLogsTheRefundWithoutSecretsNorBuyerData()
    {
        $refunds = [
            ['id' => 555000111, 'payment_id' => 123456789, 'amount' => 30, 'status' => 'approved'],
            [
                'id'         => 555000222,
                'payment_id' => 123456790,
                'amount'     => 20.25,
                'status'     => 'approved',
                'payer'      => ['identification' => ['type' => 'CPF', 'number' => 'FAKEDOC0042']],
            ],
        ];

        $client = new RefundClientTwoCc(
            $this->capturingLogger(),
            $this->httpClientFactoryAnswering(json_encode($refunds)),
            $this->gatewayConfig(),
            new Json(),
            new LogSanitizer()
        );

        $response = $client->placeRequest(
            $this->transferWith(
                [
                    'store_id'          => 1,
                    'x-idempotency-key' => 'refund-key-1',
                    'payment_id'        => 'mp-multi-1',
                    'amount'            => 50.25,
                ]
            )
        );

        $this->assertSame('555000111_555000222', $response[RefundClientTwoCc::RESPONSE_REFUND_ID]);
        $this->assertCount(1, $this->logged);
        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(
            [
                'https://api.mercadopago.com/v1/asgard/multipayments/mp-multi-1/refund',
                '"id":"555000111_555000222"',
                '"status":"approved"',
                '"amount":20.25',
                '"number":"***42"',
            ]
        );
    }

    public function testLogsAnInvalidResponseWithoutSecrets()
    {
        $client = new RefundClientTwoCc(
            $this->capturingLogger(),
            $this->httpClientFactoryAnswering('<html>Bad gateway</html>'),
            $this->gatewayConfig(),
            new Json(),
            new LogSanitizer()
        );

        try {
            $client->placeRequest(
                $this->transferWith(
                    ['store_id' => 1, 'x-idempotency-key' => 'refund-key-1', 'payment_id' => 'mp-multi-1']
                )
            );
            $this->fail('An invalid JSON must throw.');
        } catch (\Exception $exc) {
            $this->assertSame('Invalid JSON was returned by the gateway', $exc->getMessage());
        }

        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(['https://api.mercadopago.com/v1/asgard/multipayments/mp-multi-1/refund']);
    }
}
