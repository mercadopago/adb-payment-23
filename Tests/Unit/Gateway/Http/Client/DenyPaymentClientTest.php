<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Http\Client;

use MercadoPago\AdbPayment\Gateway\Http\Client\DenyPaymentClient;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Http\LoggedHttpClientTrait;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5146: the payment.log entry of the payment denial has no access token nor buyer data.
 */
class DenyPaymentClientTest extends TestCase
{
    use LoggedHttpClientTrait;

    public function testLogsTheUpdateWithoutSecretsNorBuyerData()
    {
        $this->assertPaymentUpdateIsLoggedSanitized(DenyPaymentClient::class, 'cancelled');
    }

    public function testLogsAnInvalidResponseWithoutSecrets()
    {
        $this->assertInvalidPaymentUpdateIsLoggedSanitized(DenyPaymentClient::class);
    }
}
