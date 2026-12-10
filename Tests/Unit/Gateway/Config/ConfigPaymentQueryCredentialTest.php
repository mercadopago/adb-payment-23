<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Config;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\ZendClientFactory;
use Magento\Framework\Module\ResourceInterface;
use Magento\Framework\Serialize\Serializer\Json;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use PHPUnit\Framework\TestCase;

class ConfigPaymentQueryCredentialTest extends TestCase
{
    private const STORE_ID = 1;

    private const PRODUCTION_TOKEN = 'APP_USR-production';

    private const SANDBOX_TOKEN = 'TEST-sandbox';

    private function createConfig(string $environment, ?string $production, ?string $sandbox): Config
    {
        $values = [
            'payment/mercadopago_adbpayment/environment'              => $environment,
            'payment/mercadopago_adbpayment/client_secret_production' => $production,
            'payment/mercadopago_adbpayment/client_secret_sandbox'    => $sandbox,
            'payment/mercadopago_adbpayment/integrator_id'            => 'integrator',
        ];

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(function ($path) use ($values) {
            return isset($values[$path]) ? $values[$path] : null;
        });

        $clientFactory = $this->getMockBuilder(ZendClientFactory::class)
            ->disableOriginalConstructor()
            ->setMethods(['create'])
            ->getMock();

        return new Config(
            $this->createMock(ProductMetadataInterface::class),
            $this->createMock(ResourceInterface::class),
            $scopeConfig,
            new Json(),
            $clientFactory
        );
    }

    /**
     * @dataProvider credentialProvider
     */
    public function testPaymentQueryUsesTheCredentialOfThePaymentEnvironment(
        string $environment,
        ?bool $isTest,
        ?string $expected
    ): void {
        $config = $this->createConfig($environment, self::PRODUCTION_TOKEN, self::SANDBOX_TOKEN);

        $this->assertSame($expected, $config->getPaymentQueryClientSecret(self::STORE_ID, $isTest));
    }

    public function credentialProvider(): array
    {
        return [
            'legacy payment, production store' => ['production', null, self::PRODUCTION_TOKEN],
            'legacy payment, sandbox store'    => ['sandbox', null, self::SANDBOX_TOKEN],
            'test payment, production store'   => ['production', true, self::SANDBOX_TOKEN],
            'test payment, sandbox store'      => ['sandbox', true, self::SANDBOX_TOKEN],
            'production payment, sandbox store' => ['sandbox', false, self::PRODUCTION_TOKEN],
            'production payment, production'   => ['production', false, self::PRODUCTION_TOKEN],
        ];
    }

    public function testPaymentQueryFailsWithoutACredentialForTheEnvironment(): void
    {
        $config = $this->createConfig('production', self::PRODUCTION_TOKEN, null);

        $this->expectException(LocalizedException::class);

        $config->getPaymentQueryClientSecret(self::STORE_ID, true);
    }

    public function testPaymentQueryHeadersCarryTheEnvironmentCredential(): void
    {
        $config = $this->createConfig('production', self::PRODUCTION_TOKEN, self::SANDBOX_TOKEN);

        $headers = $config->getPaymentQueryClientHeaders(self::STORE_ID, true);

        $this->assertSame('Bearer '.self::SANDBOX_TOKEN, $headers['Authorization']);
        $this->assertSame(Config::PRODUCT_ID, $headers['x-product-id']);
        $this->assertSame(Config::PLATAFORM_ID, $headers['x-platform-id']);
        $this->assertSame('integrator', $headers['x-integrator-id']);
    }

    public function testPaymentQueryHeadersFailWithoutCredential(): void
    {
        $config = $this->createConfig('production', null, null);

        $this->expectException(LocalizedException::class);

        $config->getPaymentQueryClientHeaders(self::STORE_ID, null);
    }

    /**
     * @dataProvider tokenProvider
     */
    public function testIsTestToken(string $environment, bool $expected): void
    {
        $config = $this->createConfig($environment, self::PRODUCTION_TOKEN, self::SANDBOX_TOKEN);

        $this->assertSame($expected, $config->isTestToken(self::STORE_ID));
    }

    public function tokenProvider(): array
    {
        return [
            'production' => ['production', false],
            'sandbox'    => ['sandbox', true],
        ];
    }

    public function testPaymentQueriesHaveTheirOwnTimeoutAndTheCheckoutKeeps45Seconds(): void
    {
        $config = $this->createConfig('production', self::PRODUCTION_TOKEN, self::SANDBOX_TOKEN);

        $this->assertSame(
            ['maxredirects' => 0, 'timeout' => 10, 'connect_timeout' => 5, 'useragent' => 'Magento 2'],
            $config->getPaymentQueryClientConfigs()
        );
        $this->assertSame(
            ['maxredirects' => 0, 'timeout' => 45, 'useragent' => 'Magento 2'],
            $config->getClientConfigs()
        );
    }
}
