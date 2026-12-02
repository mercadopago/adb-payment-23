<?php

namespace Tests\Unit\Plugin;

use Magento\Payment\Model\Method\Free;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use MercadoPago\AdbPayment\Api\Data\FinanceCostInterface;
use MercadoPago\AdbPayment\Plugin\FreeMethodFinanceCost;
use PHPUnit\Framework\TestCase;

class FreeMethodFinanceCostTest extends TestCase
{
    /**
     * @var FreeMethodFinanceCost
     */
    private $plugin;

    /**
     * @var Free
     */
    private $free;

    public function setUp(): void
    {
        $this->plugin = new FreeMethodFinanceCost();
        $this->free = $this->getMockBuilder(Free::class)->disableOriginalConstructor()->getMock();
    }

    /**
     * @dataProvider financeCostProvider
     *
     * @param mixed $financeCost
     * @param mixed $baseFinanceCost
     */
    public function testFreeMethodIsUnavailableWithFinanceCost($financeCost, $baseFinanceCost)
    {
        $this->assertFalse(
            $this->plugin->afterIsAvailable($this->free, true, $this->createQuote($financeCost, $baseFinanceCost))
        );
    }

    /**
     * @return array
     */
    public function financeCostProvider()
    {
        return [
            'discount for payment at sight' => [-100.00, -100.00],
            'finance cost'                  => [12.5, 12.5],
            'only base field'               => [null, '-10.0000'],
        ];
    }

    /**
     * @dataProvider withoutFinanceCostProvider
     *
     * @param mixed $financeCost
     */
    public function testKeepsAvailabilityWithoutFinanceCost($financeCost)
    {
        $quote = $this->createQuote($financeCost, $financeCost);

        $this->assertTrue($this->plugin->afterIsAvailable($this->free, true, $quote));
        $this->assertFalse($this->plugin->afterIsAvailable($this->free, false, $quote));
    }

    /**
     * @return array
     */
    public function withoutFinanceCostProvider()
    {
        return [
            'null'        => [null],
            'zero'        => [0],
            'stored zero'   => ['0.0000'],
        ];
    }

    public function testKeepsResultWithoutQuote()
    {
        $this->assertTrue($this->plugin->afterIsAvailable($this->free, true, null));
        $this->assertTrue(
            $this->plugin->afterIsAvailable($this->free, true, $this->createMock(CartInterface::class))
        );
    }

    /**
     * @param mixed $financeCost
     * @param mixed $baseFinanceCost
     *
     * @return Quote
     */
    private function createQuote($financeCost, $baseFinanceCost)
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $quote->setData(FinanceCostInterface::FINANCE_COST_AMOUNT, $financeCost);
        $quote->setData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT, $baseFinanceCost);

        return $quote;
    }
}
