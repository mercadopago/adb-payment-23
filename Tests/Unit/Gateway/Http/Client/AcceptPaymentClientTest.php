<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Http\Client;

use MercadoPago\AdbPayment\Gateway\Http\Client\AcceptPaymentClient;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Http\LoggedHttpClientTrait;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5146: the payment.log entry of the payment capture has no access token nor buyer data.
 */
class AcceptPaymentClientTest extends TestCase
{
    use LoggedHttpClientTrait;

    public function testLogsTheUpdateWithoutSecretsNorBuyerData()
    {
        $this->assertPaymentUpdateIsLoggedSanitized(AcceptPaymentClient::class, 'approved');
    }

    public function testLogsAnInvalidResponseWithoutSecrets()
    {
        $this->assertInvalidPaymentUpdateIsLoggedSanitized(AcceptPaymentClient::class);
    }
}
