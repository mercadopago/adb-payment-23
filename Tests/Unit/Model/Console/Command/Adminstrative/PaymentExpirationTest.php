<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Model\Console\Command\Adminstrative;

use Exception;
use Magento\Framework\App\State;
use Magento\Payment\Model\Method\Logger;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Model\Console\Command\Adminstrative\PaymentExpiration;
use MercadoPago\AdbPayment\Model\MPApi\PreferenceExpiration;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PaymentExpirationTest extends TestCase
{
    private const CURRENT_HEADERS = ['Authorization' => 'Bearer CURRENT'];

    private const CHECKOUT_LIMITS = ['maxredirects' => 0, 'timeout' => 45, 'useragent' => 'Magento 2'];

    /**
     * @var PreferenceExpiration|MockObject
     */
    private $preferenceExpirationMock;

    /**
     * @var array
     */
    private $logged = [];

    /**
     * @var PaymentExpiration
     */
    private $paymentExpiration;

    protected function setUp(): void
    {
        $this->logged = [];
        $logger = $this->createMock(Logger::class);
        $logger->method('debug')->willReturnCallback(function ($data) {
            $this->logged[] = $data;
        });

        $config = $this->createMock(Config::class);
        $config->method('getClientHeaders')->with(3)->willReturn(self::CURRENT_HEADERS);
        $config->method('getClientConfigs')->willReturn(self::CHECKOUT_LIMITS);

        $this->preferenceExpirationMock = $this->createMock(PreferenceExpiration::class);

        $this->paymentExpiration = new PaymentExpiration(
            $logger,
            $this->createMock(State::class),
            $config,
            $this->preferenceExpirationMock
        );
    }

    public function testExpiresWithTheCurrentCredentialAndTheCheckoutLimits(): void
    {
        // Outside the cron (order_cancel_after, CLI): the store's current credential, 45 s as before.
        $this->preferenceExpirationMock->expects($this->once())->method('expire')
            ->with('123-pref', self::CURRENT_HEADERS, self::CHECKOUT_LIMITS);

        $this->assertTrue($this->paymentExpiration->setExpiration('123-pref', 3));
        $this->assertSame([], $this->logged);
    }

    public function testFailureIsLoggedAndReported(): void
    {
        $this->preferenceExpirationMock->method('expire')
            ->willThrowException(new Exception('Invalid HTTP status returned by Mercado Pago: 404'));

        $this->assertFalse($this->paymentExpiration->setExpiration('123-pref', 3));
        $this->assertSame([['error' => 'Invalid HTTP status returned by Mercado Pago: 404']], $this->logged);
    }

    public function testExpireDoesNotThrow(): void
    {
        $this->preferenceExpirationMock->method('expire')->willThrowException(new Exception('timeout'));

        $this->paymentExpiration->expire('123-pref', 3);

        $this->assertCount(1, $this->logged);
    }
}
