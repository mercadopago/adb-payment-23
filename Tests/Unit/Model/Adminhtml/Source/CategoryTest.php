<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Model\Adminhtml\Source;

use Magento\Framework\Serialize\Serializer\Json;
use MercadoPago\AdbPayment\Gateway\Http\LogSanitizer;
use MercadoPago\AdbPayment\Model\Adminhtml\Source\Category;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Http\LoggedHttpClientTrait;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5146: the categories lookup no longer dumps the HTTP client (with its Authorization header) to the log.
 */
class CategoryTest extends TestCase
{
    use LoggedHttpClientTrait;

    public function testLogsTheCategoriesWithoutTheHttpClient()
    {
        $category = new Category(
            $this->capturingLogger(),
            $this->gatewayConfig(),
            new Json(),
            $this->httpClientFactoryAnswering('[{"id":"others","description":"Others"}]'),
            new LogSanitizer()
        );

        $options = $category->toOptionArray();

        $this->assertSame('others', $options[1]['value']);
        $this->assertCount(1, $this->logged);
        $this->assertLogHasNoSecretNorPersonalData();
        $this->assertSame('https://api.mercadopago.com/item_categories', $this->logged[0]['url']);
        $this->assertSame([['id' => 'others', 'description' => 'Others']], $this->logged[0]['response']);
    }
}
