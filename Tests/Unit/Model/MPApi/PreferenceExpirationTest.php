<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Model\MPApi;

use Exception;
use MercadoPago\AdbPayment\Model\MPApi\PaymentLookup;
use MercadoPago\AdbPayment\Model\MPApi\PreferenceExpiration;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PreferenceExpirationTest extends TestCase
{
    private const HEADERS = ['Authorization' => 'Bearer SECRET-TOKEN'];

    /**
     * @var PaymentLookup|MockObject
     */
    private $paymentLookupMock;

    /**
     * @var PreferenceExpiration
     */
    private $preferenceExpiration;

    protected function setUp(): void
    {
        $this->paymentLookupMock = $this->createMock(PaymentLookup::class);
        $this->preferenceExpiration = new PreferenceExpiration($this->paymentLookupMock);
    }

    public function testExpireSendsThePutWithoutBodyOnTheExpireActionWithTheQueryLimitsByDefault(): void
    {
        $this->paymentLookupMock->expects($this->once())->method('put')->with(
            '/checkout/preferences/123-pref%2F1/expire',
            '',
            self::HEADERS,
            null
        )->willReturn(['id' => '123-pref/1']);

        $this->preferenceExpiration->expire('123-pref/1', self::HEADERS);
    }

    public function testExpireUsesTheLimitsOfTheCaller(): void
    {
        $limits = ['timeout' => 45, 'maxredirects' => 0, 'useragent' => 'Magento 2'];
        $this->paymentLookupMock->expects($this->once())->method('put')
            ->with('/checkout/preferences/pref/expire', '', self::HEADERS, $limits)
            ->willReturn([]);

        $this->preferenceExpiration->expire('pref', self::HEADERS, $limits);
    }

    public function testExpireThrowsWhenTheRequestFails(): void
    {
        $this->paymentLookupMock->method('put')->willThrowException(new Exception('Invalid HTTP status'));

        $this->expectException(Exception::class);

        $this->preferenceExpiration->expire('pref', self::HEADERS);
    }
}
