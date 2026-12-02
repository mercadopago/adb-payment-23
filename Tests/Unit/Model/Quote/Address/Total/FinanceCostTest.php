<?php

namespace Tests\Unit\Model\Quote\Address\Total;

use Magento\Checkout\Model\Session;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Api\Data\ShippingInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\QuoteValidator;
use MercadoPago\AdbPayment\Model\FinanceCost\CardFinanceCost;
use MercadoPago\AdbPayment\Model\Quote\Address\Total\FinanceCost;
use PHPUnit\Framework\TestCase;

class FinanceCostTest extends TestCase
{
    /**
     * @var array
     */
    private $quoteData;

    /**
     * @var FinanceCost
     */
    private $collector;

    /**
     * @var string|null
     */
    private $paymentMethod;

    public function setUp(): void
    {
        $this->collector = new FinanceCost(
            $this->createMock(QuoteValidator::class),
            $this->getMockBuilder(Session::class)->disableOriginalConstructor()->getMock(),
            $this->createMock(PaymentInterface::class),
            new CardFinanceCost()
        );
        $this->collector->setCode('finance_cost_amount');
        $this->paymentMethod = null;
    }

    /**
     * @dataProvider cardMethodProvider
     *
     * @param string|null $method
     */
    public function testAppliesFinanceCostForCardMethodsOrNoMethodYet($method)
    {
        $this->paymentMethod = $method;

        $total = $this->collect(12.5, 12.5, 100.00, 100.00);

        $this->assertEquals(12.5, $total->getTotalAmount('finance_cost_amount'));
        $this->assertEquals(12.5, $this->quoteData['base_finance_cost_amount']);
    }

    /**
     * @return array
     */
    public function cardMethodProvider()
    {
        return [
            'no method yet' => [null],
            'empty method'  => [''],
            'card'          => ['mercadopago_adbpayment_cc'],
            'saved card'    => ['mercadopago_adbpayment_cc_vault'],
            'two cards'     => ['mercadopago_adbpayment_twocc'],
        ];
    }

    /**
     * @dataProvider otherMethodProvider
     *
     * @param string $method
     */
    public function testDropsFinanceCostForOtherMethods($method)
    {
        $this->paymentMethod = $method;

        $total = $this->collect(12.5, 12.5, 100.00, 100.00);

        $this->assertEquals(0, $total->getTotalAmount('finance_cost_amount'));
        $this->assertNull($this->quoteData['finance_cost_amount']);
        $this->assertNull($this->quoteData['base_finance_cost_amount']);
    }

    /**
     * @return array
     */
    public function otherMethodProvider()
    {
        return [
            'free'         => ['free'],
            'offline'      => ['checkmo'],
            'pix'          => ['mercadopago_adbpayment_pix'],
            'checkout pro' => ['mercadopago_adbpayment_checkout_pro'],
        ];
    }

    public function testAppliesCoherentFinanceCost()
    {
        $total = $this->collect(12.5, 12.5, 100.00, 100.00);

        $this->assertEquals(12.5, $total->getTotalAmount('finance_cost_amount'));
        $this->assertEquals(12.5, $total->getBaseTotalAmount('base_finance_cost_amount'));
        $this->assertEquals(12.5, $this->quoteData['finance_cost_amount']);
    }

    public function testAppliesDiscountForPaymentAtSight()
    {
        $total = $this->collect(-10.0, -10.0, 100.00, 100.00);

        $this->assertEquals(-10.0, $total->getTotalAmount('finance_cost_amount'));
    }

    public function testAppliesFinanceCostPerCurrency()
    {
        $total = $this->collect(62.5, 12.5, 500.00, 100.00);

        $this->assertEquals(62.5, $total->getTotalAmount('finance_cost_amount'));
        $this->assertEquals(12.5, $total->getBaseTotalAmount('base_finance_cost_amount'));
    }

    /**
     * @dataProvider incoherentProvider
     *
     * @param float $financeCost
     * @param float $baseFinanceCost
     * @param float $amount
     * @param float $baseAmount
     */
    public function testDropsFinanceCostThatWouldNotKeepGrandTotalAboveZero(
        $financeCost,
        $baseFinanceCost,
        $amount,
        $baseAmount
    ) {
        $total = $this->collect($financeCost, $baseFinanceCost, $amount, $baseAmount);

        $this->assertEquals(0, $total->getTotalAmount('finance_cost_amount'));
        $this->assertEquals(0, $total->getBaseTotalAmount('base_finance_cost_amount'));
        $this->assertNull($this->quoteData['finance_cost_amount']);
        $this->assertNull($this->quoteData['base_finance_cost_amount']);
    }

    /**
     * @return array
     */
    public function incoherentProvider()
    {
        return [
            'zeroes the grand total'          => [-100.00, -100.00, 100.00, 100.00],
            'cart reduced after cost was set' => [-60.00, -60.00, 50.00, 50.00],
            'zeroes the store currency total' => [-500.00, -99.00, 500.00, 100.00],
            'above the upper bound'           => [300.01, 300.01, 100.00, 100.00],
            'empty cart amount'               => [10.00, 10.00, 0, 0],
        ];
    }

    public function testDropsFinanceCostWhenOrderIsPlacedWithOtherMethod()
    {
        // mp-set-finance-cost set the card method on the quote; the shopper then places the order
        // with a method that is not a card method (payment-information saves it before collecting).
        $this->paymentMethod = 'mercadopago_adbpayment_cc';
        $this->collect(12.5, 12.5, 100.00, 100.00);
        $this->assertEquals(12.5, $this->quoteData['base_finance_cost_amount']);

        $this->paymentMethod = 'mercadopago_adbpayment_checkout_pro';
        $total = $this->collect(
            $this->quoteData['finance_cost_amount'],
            $this->quoteData['base_finance_cost_amount'],
            100.00,
            100.00
        );

        $this->assertEquals(0, $total->getTotalAmount('finance_cost_amount'));
        $this->assertNull($this->quoteData['base_finance_cost_amount']);
    }

    public function testDoesNothingWithoutFinanceCost()
    {
        $total = $this->collect(null, null, 0, 0);

        $this->assertEquals(0, $total->getTotalAmount('finance_cost_amount'));
        $this->assertArrayNotHasKey('finance_cost_amount', array_filter($this->quoteData));
    }

    public function testFetchExposesBaseFinanceCost()
    {
        $result = $this->collector->fetch($this->createFetchQuote(2.20, 10.98), new Total([], new Json()));

        $this->assertSame('finance_cost_amount', $result['code']);
        $this->assertSame(2.20, $result['value']);
        $this->assertSame(10.98, $result['base_value']);
    }

    public function testFetchReturnsNothingWithoutFinanceCost()
    {
        $this->assertNull($this->collector->fetch($this->createFetchQuote(null, null), new Total([], new Json())));
    }

    /**
     * @param float|null $financeCost
     * @param float|null $baseFinanceCost
     *
     * @return Quote|\PHPUnit\Framework\MockObject\MockObject
     */
    private function createFetchQuote($financeCost, $baseFinanceCost)
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getPayment'])
            ->addMethods(['getFinanceCostAmount', 'getBaseFinanceCostAmount'])
            ->getMock();
        $quote->method('getFinanceCostAmount')->willReturn($financeCost);
        $quote->method('getBaseFinanceCostAmount')->willReturn($baseFinanceCost);

        return $quote;
    }

    /**
     * @param float|null $financeCost
     * @param float|null $baseFinanceCost
     * @param float      $amount      Store currency amount collected before the finance cost.
     * @param float      $baseAmount  Base currency amount collected before the finance cost.
     *
     * @return Total
     */
    private function collect($financeCost, $baseFinanceCost, $amount, $baseAmount)
    {
        $this->quoteData = [
            'finance_cost_amount'      => $financeCost,
            'base_finance_cost_amount' => $baseFinanceCost,
        ];

        $payment = $this->getMockBuilder(Quote\Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMethod'])
            ->getMock();
        $payment->method('getMethod')->willReturnCallback(function () {
            return $this->paymentMethod;
        });

        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getPayment'])
            ->addMethods([
                'getFinanceCostAmount',
                'getBaseFinanceCostAmount',
                'setFinanceCostAmount',
                'setBaseFinanceCostAmount',
            ])
            ->getMock();
        $quote->method('getPayment')->willReturn($payment);
        $quote->method('getFinanceCostAmount')->willReturnCallback(function () {
            return $this->quoteData['finance_cost_amount'];
        });
        $quote->method('getBaseFinanceCostAmount')->willReturnCallback(function () {
            return $this->quoteData['base_finance_cost_amount'];
        });
        $quote->method('setFinanceCostAmount')->willReturnCallback(function ($value) use ($quote) {
            $this->quoteData['finance_cost_amount'] = $value;

            return $quote;
        });
        $quote->method('setBaseFinanceCostAmount')->willReturnCallback(function ($value) use ($quote) {
            $this->quoteData['base_finance_cost_amount'] = $value;

            return $quote;
        });

        $shipping = $this->createMock(ShippingInterface::class);
        $shipping->method('getAddress')->willReturn(
            $this->getMockBuilder(Address::class)->disableOriginalConstructor()->getMock()
        );
        $shippingAssignment = $this->createMock(ShippingAssignmentInterface::class);
        $shippingAssignment->method('getItems')->willReturn([new \stdClass()]);
        $shippingAssignment->method('getShipping')->willReturn($shipping);

        $total = new Total([], new Json());
        $total->setTotalAmount('subtotal', $amount);
        $total->setBaseTotalAmount('subtotal', $baseAmount);

        $this->collector->collect($quote, $shippingAssignment, $total);

        return $total;
    }
}
