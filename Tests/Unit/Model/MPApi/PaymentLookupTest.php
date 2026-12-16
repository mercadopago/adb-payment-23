<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Model\MPApi;

use Exception;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\ClientFactory;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Model\Method\Logger;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Model\MPApi\PaymentLookup;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PaymentLookupTest extends TestCase
{
    private const API_URL = 'https://api.mercadopago.com';

    private const QUERY_CONFIGS = [
        'maxredirects'    => 0,
        'timeout'         => 10,
        'connect_timeout' => 5,
        'useragent'       => 'Magento 2',
    ];

    private const HEADERS = ['Authorization' => 'Bearer SECRET-TOKEN', 'x-product-id' => 'product'];

    /**
     * @var Config|MockObject
     */
    private $configMock;

    /**
     * @var Curl|MockObject
     */
    private $clientMock;

    /**
     * @var array
     */
    private $logged = [];

    /**
     * @var PaymentLookup
     */
    private $paymentLookup;

    protected function setUp(): void
    {
        $this->configMock = $this->createMock(Config::class);
        $this->configMock->method('getApiUrl')->willReturn(self::API_URL);
        $this->configMock->method('getPaymentQueryClientConfigs')->willReturn(self::QUERY_CONFIGS);
        $this->configMock->expects($this->never())->method('getClientConfigs');

        $this->clientMock = $this->createMock(Curl::class);

        $clientFactoryMock = $this->getMockBuilder(ClientFactory::class)
            ->disableOriginalConstructor()
            ->getMock();
        $clientFactoryMock->method('create')->willReturn($this->clientMock);

        $this->logged = [];
        $loggerMock = $this->createMock(Logger::class);
        $loggerMock->method('debug')->willReturnCallback(function ($data) {
            $this->logged[] = $data;
        });

        $this->paymentLookup = new PaymentLookup($this->configMock, $clientFactoryMock, new Json(), $loggerMock);
    }

    private function mockResponse(int $status, string $body): void
    {
        $this->clientMock->method('getStatus')->willReturn($status);
        $this->clientMock->method('getBody')->willReturn($body);
    }

    private function assertLogHasNoSecretNorPayload(): void
    {
        $serialized = json_encode($this->logged);
        $this->assertStringNotContainsString('SECRET-TOKEN', $serialized);
        $this->assertStringNotContainsString('Authorization', $serialized);
        $this->assertStringNotContainsString('buyer@example.com', $serialized);
    }

    public function testSearchMerchantOrdersByPreference(): void
    {
        $body = ['elements' => [['id' => 1, 'payer' => ['email' => 'buyer@example.com'], 'payments' => []]], 'total' => 1];

        $this->clientMock->expects($this->once())->method('setHeaders')->with(self::HEADERS);
        $this->clientMock->expects($this->once())->method('get')
            ->with(self::API_URL.PaymentLookup::MERCHANT_ORDERS_SEARCH_PATH.'?preference_id=pref-1');
        $this->mockResponse(200, json_encode($body));

        $this->assertSame($body, $this->paymentLookup->searchMerchantOrders('pref-1', self::HEADERS));

        $this->assertSame(
            [[
                'url'    => self::API_URL.PaymentLookup::MERCHANT_ORDERS_SEARCH_PATH,
                'method' => PaymentLookup::METHOD_GET,
                'query'  => ['preference_id' => 'pref-1'],
                'status' => 200,
                'error'  => null,
            ]],
            $this->logged
        );
        $this->assertLogHasNoSecretNorPayload();
    }

    public function testEveryLookupUsesThePaymentQueryTimeoutWithoutRedirects(): void
    {
        $this->clientMock->expects($this->exactly(2))->method('setTimeout')->with(10);
        $this->clientMock->expects($this->exactly(2))->method('setOptions')->with([
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS      => 0,
            CURLOPT_USERAGENT      => 'Magento 2',
        ]);
        $this->mockResponse(200, '{"elements":[]}');

        $this->paymentLookup->searchMerchantOrders('pref-1', self::HEADERS);
        $this->paymentLookup->getPayment('123', self::HEADERS);
    }

    public function testEmptyHeaderValuesAreNotSent(): void
    {
        $this->clientMock->expects($this->once())->method('setHeaders')->with(self::HEADERS);
        $this->mockResponse(200, '{"id":1}');

        $this->paymentLookup->getPayment('1', self::HEADERS + ['x-integrator-id' => null, 'x-empty' => '']);
    }

    public function testGetPayment(): void
    {
        $body = ['id' => 123, 'status' => 'approved', 'payer' => ['email' => 'buyer@example.com']];

        $this->clientMock->expects($this->once())->method('get')
            ->with(self::API_URL.PaymentLookup::PAYMENT_PATH.'123');
        $this->mockResponse(200, json_encode($body));

        $this->assertSame($body, $this->paymentLookup->getPayment('123', self::HEADERS));
        $this->assertSame(200, $this->logged[0]['status']);
        $this->assertSame([], $this->logged[0]['query']);
        $this->assertLogHasNoSecretNorPayload();
    }

    public function testGetPaymentEncodesThePaymentId(): void
    {
        $this->clientMock->expects($this->once())->method('get')
            ->with(self::API_URL.PaymentLookup::PAYMENT_PATH.'1%2F..%2Fx');
        $this->mockResponse(200, '{"id":1}');

        $this->paymentLookup->getPayment('1/../x', self::HEADERS);
    }

    /**
     * @dataProvider invalidStatusProvider
     */
    public function testHttpErrorThrowsAndIsLogged(int $status): void
    {
        $this->mockResponse($status, '{"message":"not found","payer":{"email":"buyer@example.com"}}');
        $expected = 'Invalid HTTP status returned by Mercado Pago: '.$status;

        try {
            $this->paymentLookup->getPayment('123', self::HEADERS);
            $this->fail('An exception was expected');
        } catch (Exception $exc) {
            $this->assertSame($expected, $exc->getMessage());
        }

        $this->assertSame($status, $this->logged[0]['status']);
        $this->assertSame($expected, $this->logged[0]['error']);
        $this->assertLogHasNoSecretNorPayload();
    }

    public function invalidStatusProvider(): array
    {
        return [
            'not found'   => [404],
            'unavailable' => [503],
            'redirect'    => [302],
            'no status'   => [0],
        ];
    }

    public function testInvalidJsonThrows(): void
    {
        $this->mockResponse(200, '<html>gateway timeout</html>');

        try {
            $this->paymentLookup->searchMerchantOrders('pref-1', self::HEADERS);
            $this->fail('An exception was expected');
        } catch (\UnexpectedValueException $exc) {
            $this->assertSame('Invalid JSON was returned by Mercado Pago', $exc->getMessage());
        }

        $this->assertSame('Invalid JSON was returned by Mercado Pago', $this->logged[0]['error']);
    }

    public function testBodyThatIsNotAnObjectThrows(): void
    {
        $this->mockResponse(200, '"text"');

        $this->expectException(Exception::class);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid response returned by Mercado Pago');

        $this->paymentLookup->searchMerchantOrders('pref-1', self::HEADERS);
    }

    public function testTimeoutIsRethrownAndLogged(): void
    {
        $message = 'Operation timed out after 10001 milliseconds with 0 bytes received';
        $this->clientMock->method('get')->willThrowException(new Exception($message));
        $this->clientMock->expects($this->never())->method('getStatus');

        try {
            $this->paymentLookup->getPayment('123', self::HEADERS);
            $this->fail('An exception was expected');
        } catch (Exception $exc) {
            $this->assertSame($message, $exc->getMessage());
        }

        $this->assertNull($this->logged[0]['status']);
        $this->assertSame($message, $this->logged[0]['error']);
    }

    public function testPutSendsTheBodyWithThePaymentQueryLimits(): void
    {
        $this->clientMock->expects($this->once())->method('setTimeout')->with(10);
        $this->clientMock->expects($this->once())->method('setOptions')->with([
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS      => 0,
            CURLOPT_USERAGENT      => 'Magento 2',
        ]);
        $this->clientMock->expects($this->once())->method('setOption')->with(CURLOPT_CUSTOMREQUEST, 'PUT');
        $this->clientMock->expects($this->once())->method('setHeaders')
            ->with(self::HEADERS + ['Content-Type' => 'application/json']);
        $this->clientMock->expects($this->never())->method('get');
        $this->clientMock->expects($this->once())->method('post')->with(
            self::API_URL.'/checkout/preferences/123-pref%2F1',
            '{"expires":true,"expiration_date_to":"2026-12-09"}'
        );
        $this->mockResponse(200, '{"id":"123-pref/1","payer":{"email":"buyer@example.com"}}');

        $this->paymentLookup->put(
            '/checkout/preferences/123-pref%2F1',
            '{"expires":true,"expiration_date_to":"2026-12-09"}',
            self::HEADERS
        );

        $this->assertSame(
            [[
                'url'    => self::API_URL.'/checkout/preferences/123-pref%2F1',
                'method' => PaymentLookup::METHOD_PUT,
                'query'  => [],
                'status' => 200,
                'error'  => null,
            ]],
            $this->logged
        );
        $this->assertLogHasNoSecretNorPayload();
    }

    /**
     * @dataProvider notAListProvider
     */
    public function testMerchantOrdersThatAreNotAListThrowAnUnexpectedValue(string $body, string $message): void
    {
        $this->mockResponse(200, $body);

        try {
            $this->paymentLookup->searchMerchantOrders('pref-1', self::HEADERS);
            $this->fail('An exception was expected');
        } catch (\UnexpectedValueException $exc) {
            $this->assertSame($message, $exc->getMessage());
        }

        $this->assertSame($message, $this->logged[0]['error']);
        $this->assertSame(200, $this->logged[0]['status']);
    }

    public function notAListProvider(): array
    {
        return [
            'payments as an object'       => [
                '{"elements":[{"id":1,"payments":{}}],"total":1}',
                'Mercado Pago returned payments that are not a list',
            ],
            'payments as an object, 2nd'  => [
                '{"elements":[{"id":1,"payments":[]},{"id":2,"payments":{"0":{"id":5}}}],"total":2}',
                'Mercado Pago returned payments that are not a list',
            ],
            'elements as an object'       => [
                '{"elements":{},"total":0}',
                'Mercado Pago returned merchant orders that are not a list',
            ],
        ];
    }

    /**
     * @dataProvider listProvider
     */
    public function testMerchantOrdersWithListsAreReturned(string $body): void
    {
        $this->mockResponse(200, $body);

        $this->assertSame(json_decode($body, true), $this->paymentLookup->searchMerchantOrders('pref-1', self::HEADERS));
        $this->assertNull($this->logged[0]['error']);
    }

    public function listProvider(): array
    {
        return [
            'empty payments list'   => ['{"elements":[{"id":1,"payments":[]}],"total":1}'],
            'payments list'         => ['{"elements":[{"id":1,"payments":[{"id":5},{"id":6}]}],"total":1}'],
            'elements null'         => ['{"elements":null,"total":0}'],
            'without payments'      => ['{"elements":[{"id":1}],"total":1}'],
        ];
    }

    public function testPaymentBodyIsNotCheckedForLists(): void
    {
        $this->mockResponse(200, '{"id":1,"metadata":{}}');

        $this->assertSame(['id' => 1, 'metadata' => []], $this->paymentLookup->getPayment('1', self::HEADERS));
    }

    public function testPutWithTheCheckoutLimitsSetsOnlyTheRequestLimit(): void
    {
        // Config::getClientConfigs() has no connect_timeout: only the 45 s, as the ZendClient did.
        $this->clientMock->expects($this->once())->method('setTimeout')->with(45);
        $this->clientMock->expects($this->once())->method('setOptions')->with([
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS      => 0,
            CURLOPT_USERAGENT      => 'Magento 2',
        ]);
        $this->mockResponse(200, '{"id":"pref-1"}');

        $this->assertSame(
            ['id' => 'pref-1'],
            $this->paymentLookup->put('/checkout/preferences/pref-1', '{}', self::HEADERS, [
                'maxredirects' => 0,
                'timeout'      => 45,
                'useragent'    => 'Magento 2',
            ])
        );
    }

    /**
     * PSW-5148: PUT /checkout/preferences/{id}/expire answers 200 with a null body (and an action may answer
     * with an empty one): the PUT succeeded and returns no data.
     *
     * @dataProvider emptyPutResponses
     */
    public function testPutAcceptsANullOrEmptyResponseBody(string $responseBody): void
    {
        $this->clientMock->expects($this->once())->method('post')
            ->with(self::API_URL.'/checkout/preferences/pref-1/expire', '');
        $this->mockResponse(200, $responseBody);

        $this->assertSame([], $this->paymentLookup->put('/checkout/preferences/pref-1/expire', '', self::HEADERS));
        $this->assertSame(200, $this->logged[0]['status']);
        $this->assertNull($this->logged[0]['error']);
    }

    /**
     * @return array
     */
    public function emptyPutResponses(): array
    {
        return [
            'null body'  => ['null'],
            'empty body' => [''],
            'blank body' => [" \n"],
        ];
    }

    public function testGetStillRejectsANullResponseBody(): void
    {
        $this->mockResponse(200, 'null');

        $this->expectException(\UnexpectedValueException::class);

        $this->paymentLookup->getPayment('1', self::HEADERS);
    }

    public function testLoggerFailureDoesNotTurnASentPutIntoAFailure(): void
    {
        $loggerMock = $this->createMock(Logger::class);
        $loggerMock->method('debug')->willThrowException(new \RuntimeException('payment.log is not writable'));
        $clientFactoryMock = $this->getMockBuilder(ClientFactory::class)->disableOriginalConstructor()->getMock();
        $clientFactoryMock->method('create')->willReturn($this->clientMock);
        $lookup = new PaymentLookup($this->configMock, $clientFactoryMock, new Json(), $loggerMock);
        $this->clientMock->expects($this->once())->method('post');
        $this->mockResponse(200, '{"id":"pref-1"}');

        $this->assertSame(['id' => 'pref-1'], $lookup->put('/checkout/preferences/pref-1', '{}', self::HEADERS));
    }

    public function testLoggerFailureKeepsTheRealError(): void
    {
        $loggerMock = $this->createMock(Logger::class);
        $loggerMock->method('debug')->willThrowException(new \RuntimeException('payment.log is not writable'));
        $clientFactoryMock = $this->getMockBuilder(ClientFactory::class)->disableOriginalConstructor()->getMock();
        $clientFactoryMock->method('create')->willReturn($this->clientMock);
        $lookup = new PaymentLookup($this->configMock, $clientFactoryMock, new Json(), $loggerMock);
        $this->mockResponse(503, '{}');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid HTTP status returned by Mercado Pago: 503');

        $lookup->getPayment('1', self::HEADERS);
    }

    public function testPutThrowsOnHttpError(): void
    {
        $this->mockResponse(404, '{"message":"not found"}');

        try {
            $this->paymentLookup->put('/checkout/preferences/pref-1', '{}', self::HEADERS);
            $this->fail('An exception was expected');
        } catch (Exception $exc) {
            $this->assertSame('Invalid HTTP status returned by Mercado Pago: 404', $exc->getMessage());
        }

        $this->assertSame(PaymentLookup::METHOD_PUT, $this->logged[0]['method']);
        $this->assertSame(404, $this->logged[0]['status']);
    }
}
