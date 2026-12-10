<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Http\Client;

use Magento\Framework\Serialize\Serializer\Json;
use MercadoPago\AdbPayment\Gateway\Http\Client\CreateOrderPaymentCheckoutProClient;
use MercadoPago\AdbPayment\Gateway\Http\LogSanitizer;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Http\LoggedHttpClientTrait;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5146: the payment.log entry of the Checkout Pro preference has no access token nor buyer data.
 */
class CreateOrderPaymentCheckoutProClientTest extends TestCase
{
    use LoggedHttpClientTrait;

    public function testLogsThePreferenceWithoutSecretsNorBuyerData()
    {
        $payer = $this->payerData();
        $payer['name'] = 'Joana';
        $payer['surname'] = 'Souza';
        $preference = [
            'id'                 => '1234-pref-5678',
            'external_reference' => '000000100',
            'init_point'         => 'https://www.mercadopago.com.br/checkout/v1/redirect?pref_id=1234-pref-5678',
            'payer'              => $payer,
            'shipments'          => [
                'receiver_address' => [
                    'street_name' => 'Rua das Flores',
                    'zip_code'    => '01310100',
                    'state_name'  => 'SP',
                ],
            ],
        ];

        $client = new CreateOrderPaymentCheckoutProClient(
            $this->capturingLogger(),
            $this->httpClientFactoryAnswering(json_encode($preference)),
            $this->gatewayConfig(),
            new Json(),
            new LogSanitizer()
        );

        $response = $client->placeRequest(
            $this->transferWith(
                [
                    'store_id'           => 1,
                    'external_reference' => '000000100',
                    'payer'              => $payer,
                    'shipments'          => $preference['shipments'],
                ]
            )
        );

        $this->assertSame('1234-pref-5678', $response[CreateOrderPaymentCheckoutProClient::EXT_ORD_ID]);
        $this->assertSame('buyer@example.com', json_decode($this->sentBodies[0], true)['payer']['email']);
        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(
            [
                'https://api.mercadopago.com/v1/asgard/preferences',
                '"x-integrator-id":"INTEGRATOR"',
                '"id":"1234-pref-5678"',
                '"external_reference":"000000100"',
                'pref_id=1234-pref-5678',
                '"state_name":"SP"',
                '"name":"J***"',
            ]
        );
    }
}
