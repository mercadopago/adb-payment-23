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
use MercadoPago\AdbPayment\Model\MPApi\NotificationNotFoundException;
use PHPUnit\Framework\TestCase;

/**
 * Notification::get() tells a notification Mercado Pago does not know (404) from the other failures.
 */
class NotificationNotFoundExceptionTest extends TestCase
{
    /**
     * @dataProvider responseProvider
     *
     * @param int         $status
     * @param string      $body
     * @param string|null $exception
     */
    public function testTheStatusOfTheResponseSelectsTheException($status, $body, $exception)
    {
        $response = $this->getMockBuilder(\Zend_Http_Response::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getBody', 'getStatus'])
            ->getMock();
        $response->method('getBody')->willReturn($body);
        $response->method('getStatus')->willReturn($status);

        $client = $this->createMock(ZendClient::class);
        $client->method('request')->willReturn($response);
        $clientFactory = $this->createMock(ZendClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $config = $this->createMock(Config::class);
        $config->method('getApiUrl')->willReturn('https://api.mercadopago.com');
        $config->method('getClientConfigs')->willReturn([]);
        $config->method('getClientHeaders')->willReturn([]);

        $notification = new Notification(
            $config,
            $clientFactory,
            new Json(),
            $this->createMock(Logger::class),
            new LogSanitizer()
        );

        if ($exception === null) {
            $this->assertSame(['status' => 'approved'], $notification->get('P-1', '1'));

            return;
        }

        try {
            $notification->get('P-1', '1');
            $this->fail('No exception was thrown.');
        } catch (Exception $exc) {
            $this->assertSame($exception, get_class($exc));
            $this->assertStringStartsWith('Invalid request to asgard notification: ', $exc->getMessage());
        }
    }

    /**
     * @return array
     */
    public function responseProvider()
    {
        $notFound = '{"code":"CPP_NT_0602004","status":404,"message":"1003 - KVS getValue not found"}';

        return [
            'found'          => [200, '{"status":"approved"}', null],
            'not found'      => [404, $notFound, NotificationNotFoundException::class],
            'unauthorized'   => [401, '{"status":401}', Exception::class],
            'gateway failed' => [502, '{"status":502}', Exception::class],
        ];
    }
}
