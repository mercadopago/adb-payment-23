<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Model\Adminhtml\Source;

use MercadoPago\AdbPayment\Model\Adminhtml\Source\Category;
use PHPUnit\Framework\TestCase;

class CategoryTest extends TestCase
{
    public function testOptionsContainTheStaticCategoriesInOrder()
    {
        $options = (new Category())->toOptionArray();

        $this->assertSame([
            '', 'art', 'baby', 'coupons', 'donations', 'computing', 'cameras',
            'video_games', 'television', 'car_electronics', 'electronics',
            'automotive', 'entertainment', 'fashion', 'games', 'home',
            'musical', 'phones', 'services', 'learnings', 'tickets',
            'travels', 'virtual_goods', 'others',
        ], array_column($options, 'value'));
        $this->assertSame('Please select a category', (string) $options[0]['label']);
        $this->assertSame('Collectibles & Art', (string) $options[1]['label']);
        $this->assertSame('Other categories', (string) $options[23]['label']);
    }
}
