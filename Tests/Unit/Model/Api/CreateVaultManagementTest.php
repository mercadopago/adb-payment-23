<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Model\Api;

use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Gateway\ConfigInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use MercadoPago\AdbPayment\Gateway\Http\LogSanitizer;
use MercadoPago\AdbPayment\Model\Api\CreateVaultManagement;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Http\LoggedHttpClientTrait;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5146: the customer and card calls of the vault log no card token nor buyer data.
 */
class CreateVaultManagementTest extends TestCase
{
    use LoggedHttpClientTrait;

    /**
     * @param string $responseBody
     *
     * @return CreateVaultManagement
     */
    private function vault(string $responseBody): CreateVaultManagement
    {
        return new CreateVaultManagement(
            $this->capturingLogger(),
            $this->createMock(CartRepositoryInterface::class),
            $this->createMock(ConfigInterface::class),
            $this->gatewayConfig(),
            $this->httpClientFactoryAnswering($responseBody),
            new Json(),
            new LogSanitizer()
        );
    }

    /**
     * @return object
     */
    private function quote()
    {
        return new class {
            public function getCustomerEmail()
            {
                return 'buyer@example.com';
            }

            public function getCustomerFirstName()
            {
                return 'Joana';
            }

            public function getCustomerLastName()
            {
                return 'Souza';
            }
        };
    }

    /**
     * @return array
     */
    private function vaultData(): array
    {
        return [
            'token'                => self::$fakeCardToken,
            'identificationType'   => 'CPF',
            'identificationNumber' => 'FAKEDOC0042',
        ];
    }

    public function testCreateUserLogsNoBuyerData()
    {
        $body = '{"id":"777-customer","email":"buyer@example.com","first_name":"Joana","last_name":"Souza",'
            . '"identification":{"type":"CPF","number":"FAKEDOC0042"}}';

        $response = $this->vault($body)->createUser(1, $this->quote(), $this->vaultData());

        $this->assertSame('777-customer', $response[CreateVaultManagement::USER_ID]);
        $this->assertSame('buyer@example.com', json_decode($this->sentBodies[0], true)['email']);
        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(['https://api.mercadopago.com/v1/customers', '"id":"777-customer"']);
    }

    public function testCreateUserLogsAnInvalidResponseWithoutTheCardToken()
    {
        try {
            $this->vault('<html>Bad gateway</html>')->createUser(1, $this->quote(), $this->vaultData());
            $this->fail('An invalid JSON must throw.');
        } catch (\Exception $exc) {
            $this->assertSame('Invalid JSON was returned by the gateway', $exc->getMessage());
        }

        $this->assertLogHasNoSecretNorPersonalData();
        // The URL logged is the one called, not a fixed customer.
        $this->assertLogKeeps(['"url":"https://api.mercadopago.com/v1/customers"', '"token":"***wxyz"']);
    }

    public function testFindUserLogsNoBuyerData()
    {
        $body = '{"paging":{"total":1},"results":[{"id":"777-customer","email":"buyer@example.com"}]}';

        $response = $this->vault($body)->findUser(1, $this->quote());

        $this->assertSame('777-customer', $response[CreateVaultManagement::USER_ID]);
        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(['https://api.mercadopago.com/v1/customers/search', '"id":"777-customer"']);
    }

    public function testSaveCcNumberLogsNoCardTokenNorBuyerData()
    {
        $body = '{"id":"888-card","last_four_digits":"6351","cardholder":{"name":"Joana Souza",'
            . '"identification":{"type":"CPF","number":"FAKEDOC0042"}}}';

        $response = $this->vault($body)->saveCcNumber(1, '777-customer', $this->vaultData());

        $this->assertSame('888-card', $response[CreateVaultManagement::CARD_ID]);
        $this->assertSame(self::$fakeCardToken, json_decode($this->sentBodies[0], true)['token']);
        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertLogKeeps(
            [
                'https://api.mercadopago.com/v1/customers/777-customer/cards',
                '"id":"888-card"',
                '"last_four_digits":"6351"',
            ]
        );
    }
}
