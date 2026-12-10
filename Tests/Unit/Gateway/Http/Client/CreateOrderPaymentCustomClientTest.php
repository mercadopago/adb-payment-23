<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Http\Client;

use Magento\Framework\Serialize\Serializer\Json;
use MercadoPago\AdbPayment\Gateway\Http\Client\CreateOrderPaymentCustomClient;
use MercadoPago\AdbPayment\Gateway\Http\LogSanitizer;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Http\LoggedHttpClientTrait;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5146: the payment.log entry of the payment creation has no access token, card token nor buyer data.
 */
class CreateOrderPaymentCustomClientTest extends TestCase
{
    use LoggedHttpClientTrait;

    /**
     * @param string $responseBody
     *
     * @return CreateOrderPaymentCustomClient
     */
    private function client(string $responseBody): CreateOrderPaymentCustomClient
    {
        return new CreateOrderPaymentCustomClient(
            $this->capturingLogger(),
            $this->httpClientFactoryAnswering($responseBody),
            $this->gatewayConfig(),
            new Json(),
            new LogSanitizer()
        );
    }

    /**
     * @return array
     */
    private function request(): array
    {
        return [
            'store_id'           => 1,
            'transaction_amount' => 150.5,
            'external_reference' => '000000100',
            'payment_method_id'  => 'master',
            'installments'       => 1,
            'token'              => self::$fakeCardToken,
            'payer'              => $this->payerData(),
        ];
    }

    public function testLogsTheCardPaymentWithoutSecretsNorBuyerData()
    {
        $response = $this->client(json_encode($this->paymentData()))->placeRequest($this->transferWith($this->request()));

        $this->assertSame(1, $response[CreateOrderPaymentCustomClient::RESULT_CODE]);
        $this->assertSame(123456789, $response[CreateOrderPaymentCustomClient::EXT_ORD_ID]);
        $this->assertCount(1, $this->logged);
        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(
            [
                'https://api.mercadopago.com/v2/asgard/payments',
                '"x-product-id":"PRODUCT"',
                '"x-integrator-id":"INTEGRATOR"',
                '"id":123456789',
                '"status":"approved"',
                '"status_detail":"accredited"',
                '"transaction_amount":150.5',
                '"external_reference":"000000100"',
                '"authorization_code":"301299"',
                '"last_four_digits":"6351"',
                '"token":"***wxyz"',
                '"number":"***42"',
                '"email":"b***@example.com"',
            ]
        );
    }

    /**
     * The token and the buyer data still go to Mercado Pago: only the log is sanitized.
     */
    public function testSendsTheRequestUnchanged()
    {
        $this->client(json_encode($this->paymentData()))->placeRequest($this->transferWith($this->request()));

        $sent = json_decode($this->sentBodies[0], true);
        $this->assertSame(self::$fakeCardToken, $sent['token']);
        $this->assertSame('buyer@example.com', $sent['payer']['email']);
        $this->assertSame('FAKEDOC0042', $sent['payer']['identification']['number']);
        $this->assertArrayNotHasKey('store_id', $sent);
    }

    /**
     * The log is written in finally, also when the gateway answers something that is not JSON.
     */
    public function testLogsAnInvalidResponseWithoutTheToken()
    {
        try {
            $this->client('<html>Bad gateway</html>')->placeRequest($this->transferWith($this->request()));
            $this->fail('An invalid JSON must throw.');
        } catch (\Exception $exc) {
            $this->assertSame('Invalid JSON was returned by the gateway', $exc->getMessage());
        }

        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(['<html>Bad gateway</html>']);
    }

    public function testLogsARejectedPaymentWithItsStatusDetail()
    {
        $payment = $this->paymentData('rejected');
        $payment['status_detail'] = 'cc_rejected_other_reason';

        $response = $this->client(json_encode($payment))->placeRequest($this->transferWith($this->request()));

        $this->assertSame(0, $response[CreateOrderPaymentCustomClient::RESULT_CODE]);
        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(['"status":"rejected"', '"status_detail":"cc_rejected_other_reason"', '"id":123456789']);
    }
}
