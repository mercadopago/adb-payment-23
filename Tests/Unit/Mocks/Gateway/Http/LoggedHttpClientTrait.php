<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Http;

use Magento\Framework\HTTP\ZendClient;
use Magento\Framework\HTTP\ZendClientFactory;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Gateway\Http\TransferInterface;
use Magento\Payment\Model\Method\Logger;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Gateway\Http\LogSanitizer;

/**
 * Doubles for the clients that call Mercado Pago and log the call (PSW-5146).
 *
 * Every value here is fake: the access token is not a real credential, the document is not a valid
 * document number and the e-mail uses the reserved example.com domain.
 */
trait LoggedHttpClientTrait
{
    /**
     * Fake access token, in the format of a Mercado Pago token.
     *
     * @var string
     */
    protected static $fakeAccessToken = 'APP_USR-0000FAKE0000-000000-fakefakefakefakefakefakefakefake-000000';

    /**
     * Fake card token: only its last 4 characters may reach the log.
     *
     * @var string
     */
    protected static $fakeCardToken = 'fakecardtoken000000000000000wxyz';

    /**
     * @var array entries given to the payment logger
     */
    protected $logged = [];

    /**
     * @var string[] bodies sent to the gateway
     */
    protected $sentBodies = [];

    /**
     * @var string[] URIs called
     */
    protected $calledUris = [];

    /**
     * Factory of a ZendClient double answering the given body.
     *
     * @param string $body
     * @param int    $status
     *
     * @return ZendClientFactory
     */
    protected function httpClientFactoryAnswering(string $body, int $status = 200): ZendClientFactory
    {
        $response = $this->createMock(\Zend_Http_Response::class);
        $response->method('getBody')->willReturn($body);
        $response->method('getStatus')->willReturn($status);

        $client = $this->createMock(ZendClient::class);
        $client->method('setUri')->willReturnCallback(
            function ($uri) use ($client) {
                $this->calledUris[] = $uri;

                return $client;
            }
        );
        $client->method('setRawData')->willReturnCallback(
            function ($body) use ($client) {
                $this->sentBodies[] = $body;

                return $client;
            }
        );
        $client->method('request')->willReturn($response);

        $factory = $this->createMock(ZendClientFactory::class);
        $factory->method('create')->willReturn($client);

        return $factory;
    }

    /**
     * Config double with the Authorization header of a (fake) access token.
     *
     * @return Config
     */
    protected function gatewayConfig(): Config
    {
        $config = $this->createMock(Config::class);
        $config->method('getApiUrl')->willReturn('https://api.mercadopago.com');
        $config->method('getClientConfigs')->willReturn(['timeout' => 45, 'maxredirects' => 0]);
        $config->method('getClientHeaders')->willReturn(
            [
                'Authorization'   => 'Bearer '.self::$fakeAccessToken,
                'x-product-id'    => 'PRODUCT',
                'x-platform-id'   => 'PLATFORM',
                'x-integrator-id' => 'INTEGRATOR',
            ]
        );

        return $config;
    }

    /**
     * Payment logger double keeping every entry.
     *
     * @return Logger
     */
    protected function capturingLogger(): Logger
    {
        $logger = $this->createMock(Logger::class);
        $logger->method('debug')->willReturnCallback(
            function ($data) {
                $this->logged[] = $data;
            }
        );

        return $logger;
    }

    /**
     * Transfer double with the given request body.
     *
     * @param array $body
     *
     * @return TransferInterface
     */
    protected function transferWith(array $body): TransferInterface
    {
        $transfer = $this->createMock(TransferInterface::class);
        $transfer->method('getBody')->willReturn($body);

        return $transfer;
    }

    /**
     * Buyer data as sent to the gateway.
     *
     * @return array
     */
    protected function payerData(): array
    {
        return [
            'email'          => 'buyer@example.com',
            'first_name'     => 'Joana',
            'last_name'      => 'Souza',
            'identification' => ['type' => 'CPF', 'number' => 'FAKEDOC0042'],
            'phone'          => ['area_code' => '11', 'number' => '987654321'],
            'address'        => [
                'street_name'   => 'Rua das Flores',
                'street_number' => '742',
                'zip_code'      => '01310100',
                'neighborhood'  => 'Bela Vista',
                'city'          => 'Sao Paulo',
                'federal_unit'  => 'SP',
            ],
        ];
    }

    /**
     * Payment as returned by the gateway, with the buyer and the card holder.
     *
     * @param string $status
     *
     * @return array
     */
    protected function paymentData(string $status = 'approved'): array
    {
        return [
            'id'                 => 123456789,
            'status'             => $status,
            'status_detail'      => 'accredited',
            'transaction_amount' => 150.5,
            'external_reference' => '000000100',
            'payment_method_id'  => 'master',
            'authorization_code' => '301299',
            'payer'              => $this->payerData(),
            'card'               => [
                'first_six_digits' => '503143',
                'last_four_digits' => '6351',
                'cardholder'       => [
                    'name'           => 'Joana Souza',
                    'identification' => ['type' => 'CPF', 'number' => 'FAKEDOC0042'],
                ],
            ],
            'additional_info'    => [
                'ip_address' => '10.0.0.1',
                'payer'      => [
                    'first_name' => 'Joana',
                    'last_name'  => 'Souza',
                    'address'    => ['street_name' => 'Rua das Flores', 'zip_code' => '01310100'],
                ],
            ],
        ];
    }

    /**
     * The whole log, as text. The JSON strings logged (request, response, header) are decoded first, so the
     * text has their keys and values unescaped.
     *
     * @return string
     */
    protected function loggedText(): string
    {
        return (string) json_encode($this->decodeJsonStrings($this->logged), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param mixed $value
     *
     * @return mixed
     */
    private function decodeJsonStrings($value)
    {
        if (is_array($value)) {
            return array_map([$this, 'decodeJsonStrings'], $value);
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                return $this->decodeJsonStrings($decoded);
            }
        }

        return $value;
    }

    /**
     * No secret nor buyer data in the log.
     *
     * @return void
     */
    protected function assertLogHasNoSecretNorPersonalData()
    {
        $this->assertNotEmpty($this->logged, 'The call was not logged.');
        $log = $this->loggedText();

        foreach ([
            'APP_USR-0000FAKE',
            self::$fakeAccessToken,
            'Bearer',
            'Authorization',
            self::$fakeCardToken,
            'FAKEDOC0042',
            'buyer@example.com',
            'Joana',
            'Souza',
            '987654321',
            'Rua das Flores',
            '01310100',
            'Bela Vista',
            '10.0.0.1',
        ] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $log);
        }
    }

    /**
     * The ids, status and amounts support needs are still in the log.
     *
     * @param string[] $expected
     *
     * @return void
     */
    protected function assertLogKeeps(array $expected)
    {
        $log = $this->loggedText();

        foreach ($expected as $value) {
            $this->assertStringContainsString($value, $log);
        }
    }

    /**
     * A payment update client (accept, cancel, deny) logs the update without secrets nor buyer data, and keeps
     * the payment id and status.
     *
     * @param string $class
     * @param string $status status answered by the gateway
     *
     * @return void
     */
    protected function assertPaymentUpdateIsLoggedSanitized(string $class, string $status)
    {
        $client = new $class(
            $this->capturingLogger(),
            $this->httpClientFactoryAnswering((string) json_encode($this->paymentData($status))),
            $this->gatewayConfig(),
            new Json(),
            new LogSanitizer()
        );

        $response = $client->placeRequest($this->transferWith(['store_id' => 1, 'mp_payment_id' => 123456789]));

        $this->assertSame(1, $response['RESULT_CODE']);
        $this->assertSame(['https://api.mercadopago.com/v1/payments/123456789'], $this->calledUris);
        $this->assertCount(1, $this->logged);
        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(
            [
                'https://api.mercadopago.com/v1/payments/123456789',
                '"id":123456789',
                '"status":"'.$status.'"',
                '"status_detail":"accredited"',
                '"transaction_amount":150.5',
                '"number":"***42"',
                '"email":"b***@example.com"',
            ]
        );
    }

    /**
     * A payment update client logs a response that is not JSON without secrets, and throws.
     *
     * @param string $class
     *
     * @return void
     */
    protected function assertInvalidPaymentUpdateIsLoggedSanitized(string $class)
    {
        $client = new $class(
            $this->capturingLogger(),
            $this->httpClientFactoryAnswering('<html>Bad gateway</html>'),
            $this->gatewayConfig(),
            new Json(),
            new LogSanitizer()
        );

        try {
            $client->placeRequest($this->transferWith(['store_id' => 1, 'mp_payment_id' => 123456789]));
            $this->fail('An invalid JSON must throw.');
        } catch (\Exception $exc) {
            $this->assertSame('Invalid JSON was returned by the gateway', $exc->getMessage());
        }

        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(['https://api.mercadopago.com/v1/payments/123456789', '"error"']);
    }
}
