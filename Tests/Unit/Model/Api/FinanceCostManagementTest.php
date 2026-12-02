<?php

namespace Tests\Unit\Model\Api;

use Magento\Payment\Model\Method\Logger;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\CartTotalRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\TotalsInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Payment;
use MercadoPago\AdbPayment\Api\Data\FinanceCostInterface;
use MercadoPago\AdbPayment\Api\Data\RulesForFinanceCostInterface;
use MercadoPago\AdbPayment\Gateway\Config\Config as MpConfig;
use MercadoPago\AdbPayment\Model\Api\FinanceCostManagement;
use PHPUnit\Framework\TestCase;

class FinanceCostManagementTest extends TestCase
{
    /**
     * Cart id.
     */
    public const CART_ID = 1;

    /**
     * @var CartRepositoryInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $cartRepositoryMock;

    /**
     * @var CartTotalRepositoryInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $cartTotalRepositoryMock;

    /**
     * @var MpConfig|\PHPUnit\Framework\MockObject\MockObject
     */
    private $mpConfigMock;

    /**
     * @var Logger|\PHPUnit\Framework\MockObject\MockObject
     */
    private $loggerMock;

    /**
     * Decimals used by MpConfig::formatPrice (0 for MCO and MLC sites).
     *
     * @var int
     */
    private $priceDecimals = 2;

    /**
     * @var array
     */
    private $quoteData;

    /**
     * @var FinanceCostManagement
     */
    private $financeCostManagement;

    /**
     * Quote payment of the mocked cart.
     *
     * @var Payment
     */
    private $quotePayment;

    public function setUp(): void
    {
        $this->cartRepositoryMock = $this->createMock(CartRepositoryInterface::class);
        $this->cartTotalRepositoryMock = $this->createMock(CartTotalRepositoryInterface::class);
        $this->mpConfigMock = $this->createMock(MpConfig::class);
        $this->mpConfigMock->method('formatPrice')->willReturnCallback(
            function ($amount) {
                return round((float) $amount, $this->priceDecimals);
            }
        );
        $this->loggerMock = $this->createMock(Logger::class);

        $this->financeCostManagement = new FinanceCostManagement(
            $this->cartRepositoryMock,
            $this->cartTotalRepositoryMock,
            $this->mpConfigMock,
            $this->loggerMock
        );
    }

    public function testStoresFinanceCostWithinRange()
    {
        $this->mockCart(100.00);

        $result = $this->saveFinanceCost(3, 112.50);

        $this->assertEquals(12.50, $this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
        $this->assertEquals(12.50, $this->quoteData[FinanceCostInterface::BASE_FINANCE_COST_AMOUNT]);
        $this->assertEquals(12.50, $result['finance_cost']['finance_cost']);
    }

    public function testIgnoresCurrentFinanceCostWhenCalculatingNewOne()
    {
        $this->mockCart(110.00, 10.00);

        $this->saveFinanceCost(3, 115.00);

        $this->assertEquals(15.00, $this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
    }

    public function testKeepsDiscountForPaymentAtSight()
    {
        $this->mockCart(100.00);

        $this->saveFinanceCost(3, 90.00);

        $this->assertEquals(-10.00, $this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
        $this->assertEquals(-10.00, $this->quoteData[FinanceCostInterface::BASE_FINANCE_COST_AMOUNT]);
    }

    public function testKeepsPlanAboveOrderAmount()
    {
        $this->mockCart(100.00);

        $this->saveFinanceCost(24, 250.00);

        $this->assertEquals(150.00, $this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
    }

    public function testAcceptsFinanceCostAtUpperBound()
    {
        $this->mockCart(100.00);

        $this->saveFinanceCost(24, 400.00);

        $this->assertEquals(
            100.00 * FinanceCostManagement::MAX_FINANCE_COST_RATIO,
            $this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]
        );
    }

    public function testCalculatesFinanceCostForSiteWithoutDecimals()
    {
        $this->priceDecimals = 0;
        $this->mockCart(100000.00);

        $this->saveFinanceCost(6, 112345.60);

        $this->assertEquals(12346.00, $this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
    }

    public function testRemovesFinanceCostForSingleInstallment()
    {
        $this->mockCart(110.00, 10.00);

        $this->saveFinanceCost(1, 100.00);

        $this->assertNull($this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
    }

    /**
     * @dataProvider incoherentTotalAmountProvider
     *
     * @param mixed $totalAmount
     */
    public function testDiscardsIncoherentFinanceCost($totalAmount)
    {
        $this->mockCart(110.00, 10.00);
        $this->loggerMock->expects($this->once())->method('debug');

        $result = $this->saveFinanceCost(12, $totalAmount);

        $this->assertNull($result['finance_cost']['finance_cost']);
        $this->assertNull($this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
        $this->assertNull($this->quoteData[FinanceCostInterface::BASE_FINANCE_COST_AMOUNT]);
    }

    /**
     * @return array
     */
    public function incoherentTotalAmountProvider()
    {
        return [
            'far above the order amount' => [1000000.00],
            'just above the upper bound' => [400.01],
            'zero total'                 => [0],
            'negative total'             => [-50.00],
            'non numeric total'          => ['abc'],
            'infinite total'             => ['1e400'],
        ];
    }

    public function testDiscardsFinanceCostOfSiteWithoutDecimalsAboveUpperBound()
    {
        $this->priceDecimals = 0;
        $this->mockCart(100000.00);

        $this->saveFinanceCost(6, 400000.60);

        $this->assertNull($this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
    }

    public function testStoresFinanceCostOfFirstCardWithinRange()
    {
        $this->mockCart(100.00);

        $result = $this->saveTwoCcFinanceCost(0, 66.00, 60.00);

        $this->assertEquals(6.00, $this->quoteData[FinanceCostInterface::FIRST_CARD_AMOUNT]);
        $this->assertEquals(6.00, $this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
        $this->assertEquals(6.00, $result['finance_cost']['finance_cost']);
    }

    public function testStoresFinanceCostOfBothCardsWithinRange()
    {
        // Grand total 106 includes the first card finance cost of 6.
        $this->mockCart(106.00, 6.00, [FinanceCostInterface::FIRST_CARD_AMOUNT => 6.00]);

        $this->saveTwoCcFinanceCost(1, 42.00, 40.00);

        $this->assertEquals(8.00, $this->quoteData[FinanceCostInterface::SECOND_CARD_AMOUNT]);
        $this->assertEquals(8.00, $this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
    }

    public function testKeepsDiscountOfCard()
    {
        $this->mockCart(100.00);

        $this->saveTwoCcFinanceCost(0, 57.00, 60.00);

        $this->assertEquals(-3.00, $this->quoteData[FinanceCostInterface::FIRST_CARD_AMOUNT]);
        $this->assertEquals(-3.00, $this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
    }

    public function testKeepsCardPlanAboveCardAmount()
    {
        $this->mockCart(100.00);

        $this->saveTwoCcFinanceCost(0, 150.00, 60.00);

        $this->assertEquals(90.00, $this->quoteData[FinanceCostInterface::FIRST_CARD_AMOUNT]);
    }

    public function testCalculatesCardFinanceCostForSiteWithoutDecimals()
    {
        $this->priceDecimals = 0;
        $this->mockCart(100000.00);

        $this->saveTwoCcFinanceCost(0, 56200.40, 50000.00);

        $this->assertEquals(6200.00, $this->quoteData[FinanceCostInterface::FIRST_CARD_AMOUNT]);
    }

    /**
     * @dataProvider incoherentTwoCcProvider
     *
     * @param mixed $totalAmount
     * @param mixed $cardAmount
     */
    public function testDiscardsIncoherentFinanceCostOfCard($totalAmount, $cardAmount)
    {
        $this->mockCart(106.00, 6.00, [FinanceCostInterface::FIRST_CARD_AMOUNT => 6.00]);
        $this->loggerMock->expects($this->once())->method('debug');

        $result = $this->saveTwoCcFinanceCost(1, $totalAmount, $cardAmount);

        // Only the (already validated) first card cost remains.
        $this->assertEquals(6.00, $result['finance_cost']['finance_cost']);
        $this->assertEquals(6.00, $this->quoteData[FinanceCostInterface::SECOND_CARD_AMOUNT]);
        $this->assertEquals(6.00, $this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
    }

    /**
     * @return array
     */
    public function incoherentTwoCcProvider()
    {
        return [
            'card amount above order amount' => [5000.00, 4000.00],
            'card cost far above card'       => [100000.00, 40.00],
            'zero card amount'               => [10.00, 0],
            'negative total'                 => [-10.00, 40.00],
            'infinite total'                 => ['1e400', 40.00],
        ];
    }

    public function testRemovesFinanceCostOfFirstCardForSingleInstallment()
    {
        $this->mockCart(100.00);
        $this->loggerMock->expects($this->never())->method('debug');

        $result = $this->saveTwoCcFinanceCost(0, 66.00, 60.00, 1);

        $this->assertSame(0.0, $this->quoteData[FinanceCostInterface::FIRST_CARD_AMOUNT]);
        $this->assertSame(0.0, $this->quoteData[FinanceCostInterface::BASE_FINANCE_COST_AMOUNT]);
        $this->assertSame(0.0, $result['finance_cost']['finance_cost']);
    }

    public function testKeepsOnlyFirstCardCostWhenSecondCardHasSingleInstallment()
    {
        $this->mockCart(106.00, 6.00, [FinanceCostInterface::FIRST_CARD_AMOUNT => 6.00]);

        $this->saveTwoCcFinanceCost(1, 42.00, 40.00, 1);

        $this->assertEquals(6.00, $this->quoteData[FinanceCostInterface::SECOND_CARD_AMOUNT]);
        $this->assertEquals(6.00, $this->quoteData[FinanceCostInterface::BASE_FINANCE_COST_AMOUNT]);
    }

    /**
     * @dataProvider staleMethodProvider
     *
     * @param string|null $staleMethod
     * @param string|null $rulesMethod
     * @param string|null $expectedMethod
     */
    public function testSyncsQuotePaymentMethodWithCardMethod($staleMethod, $rulesMethod, $expectedMethod)
    {
        // E.g. a failed Checkout Pro or Pix attempt left its method on the quote.
        $this->mockCart(100.00);
        $this->quotePayment->setMethod($staleMethod);

        $this->saveFinanceCost(3, 112.50, $rulesMethod);

        $this->assertSame($expectedMethod, $this->quotePayment->getMethod());
        $this->assertEquals(12.50, $this->quoteData[FinanceCostInterface::BASE_FINANCE_COST_AMOUNT]);
    }

    /**
     * @return array
     */
    public function staleMethodProvider()
    {
        return [
            'card over checkout pro'       => [
                'mercadopago_adbpayment_checkout_pro', 'mercadopago_adbpayment_cc', 'mercadopago_adbpayment_cc',
            ],
            'card over pix'                => ['mercadopago_adbpayment_pix', 'mercadopago_adbpayment_cc', 'mercadopago_adbpayment_cc'],
            'card over offline method'     => ['checkmo', 'mercadopago_adbpayment_cc', 'mercadopago_adbpayment_cc'],
            'card without method yet'      => [null, 'mercadopago_adbpayment_cc', 'mercadopago_adbpayment_cc'],
            'saved card over checkout pro' => ['mercadopago_adbpayment_checkout_pro', null, null],
            'saved card over saved card'   => [
                'mercadopago_adbpayment_cc_vault', null, 'mercadopago_adbpayment_cc_vault',
            ],
            'saved card over card'         => ['mercadopago_adbpayment_cc', '', 'mercadopago_adbpayment_cc'],
            'unknown rules method'         => ['checkmo', 'checkmo', 'checkmo'],
        ];
    }

    public function testSyncsQuotePaymentMethodInTwoCardFlow()
    {
        $this->mockCart(100.00);
        $this->quotePayment->setMethod('mercadopago_adbpayment_checkout_pro');

        $this->saveTwoCcFinanceCost(0, 66.00, 60.00);

        $this->assertSame('mercadopago_adbpayment_twocc', $this->quotePayment->getMethod());
        $this->assertEquals(6.00, $this->quoteData[FinanceCostInterface::FIRST_CARD_AMOUNT]);
    }

    public function testStoresFinanceCostInQuoteCurrency()
    {
        $this->mockCart(100.00, null, ['base_to_quote_rate' => 5.0]);

        $this->saveFinanceCost(3, 112.50);

        $this->assertEquals(12.50, $this->quoteData[FinanceCostInterface::BASE_FINANCE_COST_AMOUNT]);
        $this->assertEquals(62.50, $this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
    }

    public function testStoresCardFinanceCostInQuoteCurrency()
    {
        $this->mockCart(100.00, null, ['base_to_quote_rate' => 5.0]);

        $this->saveTwoCcFinanceCost(0, 66.00, 60.00);

        $this->assertEquals(6.00, $this->quoteData[FinanceCostInterface::BASE_FINANCE_COST_AMOUNT]);
        $this->assertEquals(30.00, $this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
    }

    public function testDiscardsFirstCardDiscountThatZeroesOrderTotal()
    {
        $this->mockCart(100.00);

        // Card amount within the 0.01 tolerance and a cost just above minus the card amount.
        $this->saveTwoCcFinanceCost(0, 0.01, 100.01);

        $this->assertSame(0.0, $this->quoteData[FinanceCostInterface::FIRST_CARD_AMOUNT]);
        $this->assertSame(0.0, $this->quoteData[FinanceCostInterface::BASE_FINANCE_COST_AMOUNT]);
    }

    public function testTwoCardDiscountsCannotZeroOrderTotal()
    {
        $this->mockCart(100.00);

        $this->saveTwoCcFinanceCost(0, 0.01, 60.00);
        $this->saveTwoCcFinanceCost(1, 0.01, 100.00);

        $orderAmount = 100.00;
        $this->assertGreaterThan(
            0,
            $orderAmount + $this->quoteData[FinanceCostInterface::BASE_FINANCE_COST_AMOUNT]
        );
        // The second card discount is discarded; only the first card discount remains.
        $this->assertEquals(-59.99, $this->quoteData[FinanceCostInterface::FIRST_CARD_AMOUNT]);
        $this->assertEquals(-59.99, $this->quoteData[FinanceCostInterface::SECOND_CARD_AMOUNT]);
        $this->assertEquals(-59.99, $this->quoteData[FinanceCostInterface::BASE_FINANCE_COST_AMOUNT]);
    }

    public function testDiscardsBothCardCostsWhenFirstCardCostIsNoLongerCoherent()
    {
        // The order amount dropped (e.g. a coupon) after the first card cost was stored.
        $this->mockCart(-10.00, -60.00, [FinanceCostInterface::FIRST_CARD_AMOUNT => -60.00]);

        $this->saveTwoCcFinanceCost(1, 40.00, 40.00);

        $this->assertSame(0.0, $this->quoteData[FinanceCostInterface::SECOND_CARD_AMOUNT]);
        $this->assertSame(0.0, $this->quoteData[FinanceCostInterface::BASE_FINANCE_COST_AMOUNT]);
    }

    public function testDiscardsIncoherentFinanceCostOfFirstCard()
    {
        $this->mockCart(100.00);

        $this->saveTwoCcFinanceCost(0, 1000000.00, 50.00);

        $this->assertSame(0.0, $this->quoteData[FinanceCostInterface::FIRST_CARD_AMOUNT]);
        $this->assertSame(0.0, $this->quoteData[FinanceCostInterface::FINANCE_COST_AMOUNT]);
    }

    /**
     * @param float $baseGrandTotal
     * @param float $currentFinanceCost
     * @param array $data
     */
    private function mockCart($baseGrandTotal, $currentFinanceCost = null, array $data = [])
    {
        $this->quoteData = array_merge(
            [
                CartInterface::KEY_STORE_ID => 1,
                FinanceCostInterface::FINANCE_COST_AMOUNT => $currentFinanceCost,
                FinanceCostInterface::BASE_FINANCE_COST_AMOUNT => $currentFinanceCost,
            ],
            $data
        );

        $quoteMock = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getItemsCount', 'getData', 'setData', 'getPayment'])
            ->getMock();
        $quoteMock->method('getItemsCount')->willReturn(1);
        $this->quotePayment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $quoteMock->method('getPayment')->willReturn($this->quotePayment);
        $quoteMock->method('getData')->willReturnCallback(
            function ($key) {
                return isset($this->quoteData[$key]) ? $this->quoteData[$key] : null;
            }
        );
        $quoteMock->method('setData')->willReturnCallback(
            function ($key, $value) use ($quoteMock) {
                $this->quoteData[$key] = $value;

                return $quoteMock;
            }
        );

        $this->cartRepositoryMock->method('getActive')->with(self::CART_ID)->willReturn($quoteMock);
        $this->cartRepositoryMock->expects($this->atLeastOnce())->method('save')->with($quoteMock);

        // The base grand total includes the base finance cost currently stored in the quote.
        $orderAmount = $baseGrandTotal - (float) $currentFinanceCost;
        $totalsMock = $this->createMock(TotalsInterface::class);
        $totalsMock->method('getBaseGrandTotal')->willReturnCallback(
            function () use ($orderAmount) {
                return $orderAmount + (float) $this->quoteData[FinanceCostInterface::BASE_FINANCE_COST_AMOUNT];
            }
        );
        $this->cartTotalRepositoryMock->method('get')->with(self::CART_ID)->willReturn($totalsMock);
    }

    /**
     * @param int         $installment
     * @param float       $totalAmount
     * @param string|null $paymentMethod
     *
     * @return array
     */
    private function saveFinanceCost($installment, $totalAmount, $paymentMethod = 'mercadopago_adbpayment_cc')
    {
        $rulesMock = $this->createMock(RulesForFinanceCostInterface::class);
        $rulesMock->method('getPaymentMethod')->willReturn($paymentMethod);
        $rulesMock->method('getTotalAmount')->willReturn($totalAmount);

        return $this->financeCostManagement->saveFinanceCost(
            self::CART_ID,
            $this->createUserSelectMock($installment),
            $rulesMock
        );
    }

    /**
     * @param int   $cardIndex
     * @param float $totalAmount
     * @param float $cardAmount
     * @param int   $installment
     *
     * @return array
     */
    private function saveTwoCcFinanceCost($cardIndex, $totalAmount, $cardAmount, $installment = 3)
    {
        $rulesMock = $this->createMock(RulesForFinanceCostInterface::class);
        $rulesMock->method('getPaymentMethod')->willReturn('mercadopago_adbpayment_twocc');
        $rulesMock->method('getTotalAmount')->willReturn($totalAmount);
        $rulesMock->method('getCardAmount')->willReturn($cardAmount);
        $rulesMock->method('getCardIndex')->willReturn($cardIndex);

        return $this->financeCostManagement->saveFinanceCost(
            self::CART_ID,
            $this->createUserSelectMock($installment),
            $rulesMock
        );
    }

    /**
     * @param int $installment
     *
     * @return FinanceCostInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private function createUserSelectMock($installment)
    {
        $userSelectMock = $this->createMock(FinanceCostInterface::class);
        $userSelectMock->method('getSelectedInstallment')->willReturn($installment);

        return $userSelectMock;
    }
}
