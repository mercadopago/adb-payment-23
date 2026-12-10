<?php

namespace Tests\Unit\Model\MPApi;

use Exception;
use Magento\Framework\HTTP\ZendClient;
use Magento\Framework\HTTP\ZendClientFactory;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Model\Method\Logger;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Gateway\Http\LogSanitizer;
use MercadoPago\AdbPayment\Model\MPApi\Notification;
use PHPUnit\Framework\TestCase;

class NotificationTest extends TestCase
{
    /** @var array */
    private $uris = [];

    /** @var array */
    private $logged = [];

    /**
     * @param int    $status
     * @param string $body
     *
     * @return Notification
     */
    private function notification($status = 200, $body = '{"status":"approved"}')
    {
        $response = $this->createMock(\Zend_Http_Response::class);
        $response->method('getBody')->willReturn($body);
        $response->method('getStatus')->willReturn($status);

        $client = $this->createMock(ZendClient::class);
        $client->method('setUri')->willReturnCallback(
            function ($uri) use ($client) {
                $this->uris[] = $uri;

                return $client;
            }
        );
        $client->method('request')->willReturn($response);

        $factory = $this->createMock(ZendClientFactory::class);
        $factory->method('create')->willReturn($client);

        $config = $this->createMock(Config::class);
        $config->method('getApiUrl')->willReturn('https://api.mercadopago.com');
        $config->method('getClientConfigs')->willReturn([]);
        $config->method('getClientHeaders')->willReturn([]);

        $logger = $this->createMock(Logger::class);
        $logger->method('debug')->willReturnCallback(
            function ($data) {
                $this->logged[] = $data;
            }
        );

        return new Notification($config, $factory, new Json(), $logger, new LogSanitizer());
    }

    public function testReadsTheNotificationById()
    {
        $this->assertSame(['status' => 'approved'], $this->notification()->get('P-123', '1'));
        $this->assertSame(['https://api.mercadopago.com/v1/asgard/notification/P-123'], $this->uris);
    }

    /**
     * Review #42: the id is encoded, so it cannot reach another authenticated endpoint.
     */
    public function testEncodesTheIdInThePath()
    {
        $this->notification()->get('../../users/me?x=1#y', '1');

        $this->assertSame(
            ['https://api.mercadopago.com/v1/asgard/notification/..%2F..%2Fusers%2Fme%3Fx%3D1%23y'],
            $this->uris
        );
        $this->assertSame($this->uris[0], $this->logged[0]['url']);
    }

    public function testThrowsWhenTheApiAnswersAnError()
    {
        $this->expectException(Exception::class);

        $this->notification(404, '{"error":"resource not found"}')->get('P-123', '1');
    }

    /**
     * PSW-5146: the notification data is logged without the buyer data, keeping the ids and the status.
     */
    public function testLogsTheNotificationWithoutBuyerData()
    {
        $body = '{"notification_id":"P-123","transaction_id":"123456789","status":"approved","payments_details":'
            . '[{"id":123456789,"status":"approved","status_detail":"accredited",'
            . '"payer":{"email":"buyer@example.com","identification":{"type":"CPF","number":"FAKEDOC0042"}}}]}';

        $data = $this->notification(200, $body)->get('P-123', '1');

        $this->assertSame('buyer@example.com', $data['payments_details'][0]['payer']['email']);
        $log = json_encode($this->logged);
        $this->assertStringNotContainsString('buyer@example.com', $log);
        $this->assertStringNotContainsString('FAKEDOC0042', $log);
        $this->assertStringContainsString('"notification_id":"P-123"', $log);
        $this->assertStringContainsString('"status_detail":"accredited"', $log);
        $this->assertStringContainsString('"number":"***42"', $log);
    }
}
