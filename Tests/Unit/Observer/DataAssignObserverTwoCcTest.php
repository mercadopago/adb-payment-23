<?php

namespace Tests\Unit\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Payment\Model\Info;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Payment;
use MercadoPago\AdbPayment\Api\Data\FinanceCostInterface;
use MercadoPago\AdbPayment\Model\FinanceCost\CardFinanceCost;
use MercadoPago\AdbPayment\Observer\DataAssignObserverTwoCc;
use PHPUnit\Framework\TestCase;

class DataAssignObserverTwoCcTest extends TestCase
{
    public function testStoresCardCostsSavedInQuote()
    {
        // first_card_amount = 6, second_card_amount = 6 + 2 (cost of both cards).
        $payment = $this->createPayment(6.0, 8.0);

        $this->runObserver($payment, [
            'card_0_amount'       => '60.00',
            'card_0_finance_cost' => '6.00',
            'card_1_amount'       => '40.00',
            'card_1_finance_cost' => '2',
        ]);

        $this->assertSame('60.00', $payment->getAdditionalInformation('card_0_amount'));
        $this->assertSame(6.0, $payment->getAdditionalInformation('card_0_finance_cost'));
        $this->assertSame(2.0, $payment->getAdditionalInformation('card_1_finance_cost'));
    }

    public function testStoresDiscountOfCardSavedInQuote()
    {
        $payment = $this->createPayment(-3.0, -5.0);

        $this->runObserver($payment, [
            'card_0_finance_cost' => '-3.00',
            'card_1_finance_cost' => '-2.00',
        ]);

        $this->assertSame(-3.0, $payment->getAdditionalInformation('card_0_finance_cost'));
        $this->assertSame(-2.0, $payment->getAdditionalInformation('card_1_finance_cost'));
    }

    public function testAcceptsRoundingDifferenceWithinTolerance()
    {
        $payment = $this->createPayment(6.0, 8.0);

        $this->runObserver($payment, ['card_1_finance_cost' => '2.01']);

        $this->assertSame(2.0, $payment->getAdditionalInformation('card_1_finance_cost'));
    }

    /**
     * @dataProvider mismatchProvider
     *
     * @param mixed $firstCard
     * @param mixed $bothCards
     * @param mixed $secondCardCost
     */
    public function testDropsCardCostThatDoesNotMatchQuote($firstCard, $bothCards, $secondCardCost)
    {
        $payment = $this->createPayment($firstCard, $bothCards);

        $this->runObserver($payment, [
            'card_0_finance_cost' => '6.00',
            'card_1_finance_cost' => $secondCardCost,
        ]);

        $this->assertSame(6.0, $payment->getAdditionalInformation('card_0_finance_cost'));
        $this->assertNull($payment->getAdditionalInformation('card_1_finance_cost'));
    }

    /**
     * @return array
     */
    public function mismatchProvider()
    {
        return [
            'different from the quote'   => [6.0, 8.0, '120.00'],
            'second card not saved'      => [6.0, null, '2.00'],
            'second card cost discarded' => [6.0, 6.0, '2.00'],
            'non numeric cost'           => [6.0, 8.0, 'abc'],
            'empty cost'                 => [6.0, 8.0, ''],
        ];
    }

    public function testStoresFirstCardCostWhileOnlyFirstCardIsSet()
    {
        $payment = $this->createPayment(6.0, null);

        $this->runObserver($payment, ['card_0_finance_cost' => '6.00']);

        $this->assertSame(6.0, $payment->getAdditionalInformation('card_0_finance_cost'));
    }

    /**
     * @dataProvider quoteFinanceCostMismatchProvider
     *
     * @param mixed $firstCard
     * @param mixed $bothCards
     * @param mixed $quoteFinanceCost
     */
    public function testDropsAllCardCostsWhenQuoteFinanceCostDoesNotMatch($firstCard, $bothCards, $quoteFinanceCost)
    {
        $payment = $this->createPayment($firstCard, $bothCards, $quoteFinanceCost);

        $this->runObserver($payment, [
            'card_0_finance_cost' => '6.00',
            'card_1_finance_cost' => '2.00',
        ]);

        $this->assertNull($payment->getAdditionalInformation('card_0_finance_cost'));
        $this->assertNull($payment->getAdditionalInformation('card_1_finance_cost'));
    }

    /**
     * @return array
     */
    public function quoteFinanceCostMismatchProvider()
    {
        return [
            'cleared by the totals collector'   => [6.0, 8.0, null],
            'first card changed after second'   => [6.0, 8.0, 7.0],
            'first card only, different cost'   => [6.0, null, 8.0],
            'non numeric quote cost'            => [6.0, 8.0, 'abc'],
            'quote cost without card costs'     => [null, null, 8.0],
            'difference above tolerance'        => [6.0, 8.0, 8.02],
        ];
    }

    public function testAcceptsQuoteFinanceCostWithinTolerance()
    {
        $payment = $this->createPayment(6.0, 8.0, 8.01);

        $this->runObserver($payment, ['card_1_finance_cost' => '2.00']);

        $this->assertSame(2.0, $payment->getAdditionalInformation('card_1_finance_cost'));
    }

    public function testDropsCardCostsWhenQuoteHasNone()
    {
        $payment = $this->createPayment(null, null);

        $this->runObserver($payment, [
            'card_0_finance_cost' => '6.00',
            'card_1_finance_cost' => '2.00',
        ]);

        $this->assertNull($payment->getAdditionalInformation('card_0_finance_cost'));
        $this->assertNull($payment->getAdditionalInformation('card_1_finance_cost'));
    }

    public function testDropsPreviouslyStoredCostThatNoLongerMatchesQuote()
    {
        $payment = $this->createPayment(10.0, 10.0);
        $payment->setAdditionalInformation('card_0_finance_cost', '6.00');

        $this->runObserver($payment, ['card_0_amount' => '60.00']);

        $this->assertNull($payment->getAdditionalInformation('card_0_finance_cost'));
    }

    public function testDropsCardCostsWithoutQuote()
    {
        $payment = $this->getMockBuilder(Info::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();

        $this->runObserver($payment, ['card_0_finance_cost' => '6.00']);

        $this->assertNull($payment->getAdditionalInformation('card_0_finance_cost'));
    }

    /**
     * @param Info  $payment
     * @param array $additionalData
     */
    private function runObserver($payment, array $additionalData)
    {
        $observer = new DataAssignObserverTwoCc(new CardFinanceCost());
        $observer->execute(new Observer([
            'event' => new Event([
                'data'          => new DataObject([PaymentInterface::KEY_ADDITIONAL_DATA => $additionalData]),
                'payment_model' => $payment,
            ]),
        ]));
    }

    /**
     * @param mixed $firstCard        Stored first_card_amount (base currency).
     * @param mixed $bothCards        Stored second_card_amount (base currency).
     * @param mixed $quoteFinanceCost Stored base_finance_cost_amount; defaults to the cost the
     *                                checkout applied (second_card_amount, else first_card_amount).
     *
     * @return Payment|\PHPUnit\Framework\MockObject\MockObject
     */
    private function createPayment($firstCard, $bothCards, $quoteFinanceCost = false)
    {
        if ($quoteFinanceCost === false) {
            $quoteFinanceCost = $bothCards !== null ? $bothCards : $firstCard;
        }

        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getData'])
            ->getMock();
        $quote->method('getData')->willReturnMap([
            [FinanceCostInterface::FIRST_CARD_AMOUNT, null, $firstCard],
            [FinanceCostInterface::SECOND_CARD_AMOUNT, null, $bothCards],
            [FinanceCostInterface::BASE_FINANCE_COST_AMOUNT, null, $quoteFinanceCost],
        ]);

        $payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getQuote'])
            ->getMock();
        $payment->method('getQuote')->willReturn($quote);

        return $payment;
    }
}
