<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Http\Client;

use MercadoPago\AdbPayment\Gateway\Http\Client\CancelPaymentClient;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Http\LoggedHttpClientTrait;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5146: the payment.log entry of the payment cancellation has no access token nor buyer data.
 */
class CancelPaymentClientTest extends TestCase
{
    use LoggedHttpClientTrait;

    public function testLogsTheUpdateWithoutSecretsNorBuyerData()
    {
        $this->assertPaymentUpdateIsLoggedSanitized(CancelPaymentClient::class, 'cancelled');
    }

    public function testLogsAnInvalidResponseWithoutSecrets()
    {
        $this->assertInvalidPaymentUpdateIsLoggedSanitized(CancelPaymentClient::class);
    }
}
