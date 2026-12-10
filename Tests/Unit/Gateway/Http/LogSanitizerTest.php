<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Http;

use MercadoPago\AdbPayment\Gateway\Http\LogSanitizer;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5146: secrets and buyer data never reach payment.log. Every value here is fake.
 */
class LogSanitizerTest extends TestCase
{
    /**
     * Fake token in the format of a Mercado Pago access token.
     */
    private const FAKE_ACCESS_TOKEN = 'APP_USR-0000FAKE0000-000000-fakefakefakefakefakefakefakefake-000000';

    /**
     * @var LogSanitizer
     */
    private $sanitizer;

    protected function setUp(): void
    {
        $this->sanitizer = new LogSanitizer();
    }

    public function testRemovesTheAuthorizationAndTokenHeaders()
    {
        $headers = $this->sanitizer->sanitizeHeaders(
            [
                'Authorization'       => 'Bearer '.self::FAKE_ACCESS_TOKEN,
                'X-Access-Token'      => 'fake',
                'x-api-key'           => 'fake',
                'Cookie'              => 'PHPSESSID=fake',
                'x-product-id'        => 'PRODUCT',
                'x-integrator-id'     => 'INTEGRATOR',
                'X-Idempotency-Key'   => 'key-1',
                0                     => 'Authorization: Bearer '.self::FAKE_ACCESS_TOKEN,
                1                     => 'Content-Type: application/json',
            ]
        );

        $this->assertSame(
            [
                'x-product-id'      => 'PRODUCT',
                'x-integrator-id'   => 'INTEGRATOR',
                'X-Idempotency-Key' => 'key-1',
                1                   => 'Content-Type: application/json',
            ],
            $headers
        );
    }

    public function testMasksTheCardTokenAndTheSecurityCode()
    {
        $data = $this->sanitizer->sanitize(
            [
                'token'            => 'fakecardtoken000000000000000wxyz',
                'security_code'    => '123',
                'securityCode'     => '1234',
                'card_number'      => '5031433215406351',
                'transaction_info' => [['token' => 'fakecardtoken111111111111111abcd', 'installments' => 2]],
                'card'             => [
                    'first_six_digits' => '503143',
                    'last_four_digits' => '6351',
                    'security_code'    => ['length' => 3, 'card_location' => 'back'],
                ],
            ]
        );

        $this->assertSame('***wxyz', $data['token']);
        $this->assertSame('***', $data['security_code']);
        $this->assertSame('***', $data['securityCode']);
        $this->assertSame('***6351', $data['card_number']);
        $this->assertSame('***abcd', $data['transaction_info'][0]['token']);
        $this->assertSame(2, $data['transaction_info'][0]['installments']);
        $this->assertSame('503143', $data['card']['first_six_digits']);
        $this->assertSame('6351', $data['card']['last_four_digits']);
        // The security_code of a saved card is metadata (length, location), not the code itself.
        $this->assertSame(['length' => 3, 'card_location' => 'back'], $data['card']['security_code']);
    }

    public function testRedactsSecretsInTheBody()
    {
        $data = $this->sanitizer->sanitize(
            [
                'access_token'       => self::FAKE_ACCESS_TOKEN,
                'refresh_token'      => 'TG-fake',
                'client_secret'      => 'fake',
                'password'           => 'fake',
                'Authorization'      => ['Bearer fake'],
                'authorization_code' => '301299',
            ]
        );

        $this->assertSame(LogSanitizer::REDACTED, $data['access_token']);
        $this->assertSame(LogSanitizer::REDACTED, $data['refresh_token']);
        $this->assertSame(LogSanitizer::REDACTED, $data['client_secret']);
        $this->assertSame(LogSanitizer::REDACTED, $data['password']);
        $this->assertSame(LogSanitizer::REDACTED, $data['Authorization']);
        // The card authorization code helps support and is not a secret.
        $this->assertSame('301299', $data['authorization_code']);
    }

    public function testMasksTheBuyerDataKeepingWhatHelpsSupport()
    {
        $data = $this->sanitizer->sanitize(
            [
                'id'              => 123456789,
                'status'          => 'approved',
                'status_detail'   => 'accredited',
                'transaction_amount' => 150.5,
                'payer'           => [
                    'id'             => '987',
                    'email'          => 'buyer@example.com',
                    'first_name'     => 'Joana',
                    'last_name'      => 'Souza',
                    'name'           => 'Joana',
                    'surname'        => 'Souza',
                    'identification' => ['type' => 'CPF', 'number' => 'FAKEDOC0042'],
                    'phone'          => ['area_code' => '11', 'number' => 987654321],
                    'address'        => [
                        'street_name'   => 'Rua das Flores',
                        'street_number' => 742,
                        'zip_code'      => '01310100',
                        'neighborhood'  => 'Bela Vista',
                        'city'          => 'Sao Paulo',
                        'federal_unit'  => 'SP',
                    ],
                ],
                'card'            => [
                    'cardholder' => [
                        'name'           => 'Joana Souza',
                        'identification' => ['type' => 'CPF', 'number' => 'FAKEDOC0042'],
                    ],
                ],
                'additional_info' => ['ip_address' => '10.0.0.1'],
                'payment_method'  => ['id' => 'master', 'type' => 'credit_card'],
                'charges_details' => [['name' => 'mercadopago_fee', 'type' => 'fee']],
                'identificationNumber' => 'FAKEDOC0042',
                'identificationType'   => 'CPF',
                'description'     => 'Pagamento do pedido 000000100',
            ]
        );

        $this->assertSame(123456789, $data['id']);
        $this->assertSame('approved', $data['status']);
        $this->assertSame('accredited', $data['status_detail']);
        $this->assertSame(150.5, $data['transaction_amount']);
        $this->assertSame('987', $data['payer']['id']);
        $this->assertSame('b***@example.com', $data['payer']['email']);
        $this->assertSame('J***', $data['payer']['first_name']);
        $this->assertSame('S***', $data['payer']['last_name']);
        $this->assertSame('J***', $data['payer']['name']);
        $this->assertSame('S***', $data['payer']['surname']);
        $this->assertSame(['type' => 'CPF', 'number' => '***42'], $data['payer']['identification']);
        $this->assertSame(['area_code' => '11', 'number' => '***21'], $data['payer']['phone']);
        $this->assertSame(
            [
                'street_name'   => '***',
                'street_number' => '***',
                'zip_code'      => '***',
                'neighborhood'  => '***',
                'city'          => '***',
                'federal_unit'  => 'SP',
            ],
            $data['payer']['address']
        );
        $this->assertSame('J***', $data['card']['cardholder']['name']);
        $this->assertSame('***42', $data['card']['cardholder']['identification']['number']);
        $this->assertSame('***', $data['additional_info']['ip_address']);
        $this->assertSame(['id' => 'master', 'type' => 'credit_card'], $data['payment_method']);
        // "name" outside the buyer is kept: a fee, an issuer or a payment method name.
        $this->assertSame('mercadopago_fee', $data['charges_details'][0]['name']);
        $this->assertSame('***42', $data['identificationNumber']);
        $this->assertSame('CPF', $data['identificationType']);
        $this->assertSame('Pagamento do pedido 000000100', $data['description']);
    }

    public function testSanitizesAJsonStringAndKeepsItAsJson()
    {
        $json = $this->sanitizer->sanitize(
            '{"id":1,"payer":{"email":"buyer@example.com"},"notification_url":"https://store.test/mp/notification/"}'
        );

        $this->assertSame(
            '{"id":1,"payer":{"email":"b***@example.com"},"notification_url":"https://store.test/mp/notification/"}',
            $json
        );
    }

    public function testSanitizesNestedJsonStringsAndObjects()
    {
        $object = new \stdClass();
        $object->token = 'fakecardtoken000000000000000wxyz';

        $data = $this->sanitizer->sanitize(
            [
                'header'   => '{"Authorization":"Bearer fake","x-product-id":"PRODUCT"}',
                'request'  => $object,
                'response' => '[{"id":1,"email":"buyer@example.com"}]',
            ]
        );

        $this->assertSame('{"Authorization":"[REDACTED]","x-product-id":"PRODUCT"}', $data['header']);
        $this->assertSame(['token' => '***wxyz'], $data['request']);
        $this->assertSame('[{"id":1,"email":"b***@example.com"}]', $data['response']);
        $this->assertSame(['token' => '***wxyz'], $this->sanitizer->sanitize($object));
    }

    public function testScrubsTokensAndEmailsInFreeText()
    {
        $text = $this->sanitizer->sanitize(
            'Error for buyer@example.com with Bearer '.self::FAKE_ACCESS_TOKEN.' and '.self::FAKE_ACCESS_TOKEN
        );

        $this->assertSame('Error for b***@example.com with Bearer [REDACTED] and APP_USR-[REDACTED]', $text);
        $this->assertSame('<html>Bad gateway</html>', $this->sanitizer->sanitize('<html>Bad gateway</html>'));
        $this->assertSame('{not json', $this->sanitizer->sanitize('{not json'));
    }

    public function testKeepsEmptyValuesAndScalars()
    {
        $this->assertSame(
            ['email' => null, 'first_name' => '', 'token' => null, 'capture' => true, 'installments' => 1],
            $this->sanitizer->sanitize(
                ['email' => null, 'first_name' => '', 'token' => null, 'capture' => true, 'installments' => 1]
            )
        );
        $this->assertSame(10, $this->sanitizer->sanitize(10));
        $this->assertNull($this->sanitizer->sanitize(null));
    }

    public function testFullyMasksShortValues()
    {
        $data = $this->sanitizer->sanitize(
            ['token' => 'abc', 'identification' => ['number' => '123'], 'email' => 'no-at-sign', 'first_name' => ' ']
        );

        $this->assertSame('***', $data['token']);
        $this->assertSame('***', $data['identification']['number']);
        $this->assertSame('***', $data['email']);
        $this->assertSame(' ', $data['first_name']);
    }
}
