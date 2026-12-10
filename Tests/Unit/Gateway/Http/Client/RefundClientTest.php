<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Http\Client;

use Magento\Framework\Serialize\Serializer\Json;
use MercadoPago\AdbPayment\Gateway\Http\Client\RefundClient;
use MercadoPago\AdbPayment\Gateway\Http\LogSanitizer;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Http\LoggedHttpClientTrait;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5146: the payment.log entry of a refund has no access token nor buyer data, and keeps the refund id,
 * the payment id, the status and the amount.
 */
class RefundClientTest extends TestCase
{
    use LoggedHttpClientTrait;

    public function testLogsTheRefundWithoutSecretsNorBuyerData()
    {
        $refund = [
            'id'         => 555000111,
            'payment_id' => 123456789,
            'amount'     => 50.25,
            'status'     => 'approved',
            'source'     => ['id' => '42', 'name' => 'Store', 'type' => 'collector'],
            'payer'      => ['email' => 'buyer@example.com'],
        ];

        $client = new RefundClient(
            $this->capturingLogger(),
            $this->httpClientFactoryAnswering(json_encode($refund)),
            $this->gatewayConfig(),
            new Json(),
            new LogSanitizer()
        );

        $response = $client->placeRequest(
            $this->transferWith(
                [
                    'store_id'          => 1,
                    'x-idempotency-key' => 'refund-key-1',
                    'payment_id'        => 123456789,
                    'order'             => ['payment' => ['additional_information' => []]],
                    'amount'            => 50.25,
                ]
            )
        );

        $this->assertSame(1, $response['RESULT_CODE']);
        $this->assertSame(555000111, $response[RefundClient::RESPONSE_REFUND_ID]);
        $this->assertCount(1, $this->logged);
        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(
            [
                'https://api.mercadopago.com/v1/payments/123456789/refunds',
                '"id":555000111',
                '"payment_id":123456789',
                '"status":"approved"',
                '"amount":50.25',
                '"origem":"magento"',
                '"email":"b***@example.com"',
            ]
        );
    }

    public function testLogsAnInvalidResponseWithoutSecrets()
    {
        $client = new RefundClient(
            $this->capturingLogger(),
            $this->httpClientFactoryAnswering('<html>Bad gateway</html>'),
            $this->gatewayConfig(),
            new Json(),
            new LogSanitizer()
        );

        try {
            $client->placeRequest(
                $this->transferWith(
                    [
                        'store_id'          => 1,
                        'x-idempotency-key' => 'refund-key-1',
                        'payment_id'        => 123456789,
                        'order'             => ['payment' => ['additional_information' => []]],
                        'amount'            => 50.25,
                    ]
                )
            );
            $this->fail('An invalid JSON must throw.');
        } catch (\Exception $exc) {
            $this->assertSame('Invalid JSON was returned by the gateway', $exc->getMessage());
        }

        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(['https://api.mercadopago.com/v1/payments/123456789/refunds', '"amount":50.25']);
    }
}
