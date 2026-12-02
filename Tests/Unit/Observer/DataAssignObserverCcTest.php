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
use MercadoPago\AdbPayment\Observer\DataAssignObserverCc;
use MercadoPago\AdbPayment\Observer\DataAssignObserverCcVault;
use PHPUnit\Framework\TestCase;

class DataAssignObserverCcTest extends TestCase
{
    /**
     * @return array
     */
    public function observerProvider()
    {
        return [
            'card'                       => [DataAssignObserverCc::class, 'card_installments'],
            // Unused at runtime: Magento\Vault dispatches the card method event for saved cards.
            'vault observer (not fired)' => [DataAssignObserverCcVault::class, 'cc_installments'],
        ];
    }

    /**
     * @dataProvider observerProvider
     *
     * @param string $observerClass
     * @param string $installmentsKey
     */
    public function testStoresQuoteFinanceCostInsteadOfClientValue($observerClass, $installmentsKey)
    {
        $payment = $this->createPayment(12.5);

        $this->execute($observerClass, $payment, [
            $installmentsKey    => 3,
            'card_finance_cost' => 99999,
        ]);

        $this->assertSame(12.5, $payment->getAdditionalInformation('card_finance_cost'));
        $this->assertSame(3, $payment->getAdditionalInformation($installmentsKey));
    }

    public function testStoresQuoteFinanceCostForSavedCardPayload()
    {
        // Payload sent by vault.js; Magento\Vault::assignData() hands it to the card method observer.
        $payment = $this->createPayment(12.5);

        $this->execute(DataAssignObserverCc::class, $payment, [
            'card_installments' => '6',
            'card_finance_cost' => '99999',
            'public_hash'       => 'hash',
        ]);

        $this->assertSame(12.5, $payment->getAdditionalInformation('card_finance_cost'));
        $this->assertSame('6', $payment->getAdditionalInformation('card_installments'));
    }

    /**
     * @dataProvider observerProvider
     *
     * @param string $observerClass
     * @param string $installmentsKey
     */
    public function testKeepsDiscountFromQuote($observerClass, $installmentsKey)
    {
        $payment = $this->createPayment(-10.0);

        $this->execute($observerClass, $payment, [$installmentsKey => 3, 'card_finance_cost' => -10]);

        $this->assertSame(-10.0, $payment->getAdditionalInformation('card_finance_cost'));
    }

    /**
     * @dataProvider singleInstallmentProvider
     *
     * @param string $observerClass
     * @param array  $installments
     */
    public function testRemovesFinanceCostForSingleInstallment($observerClass, array $installments)
    {
        // Same rule as FinanceCostManagement: a single installment has no finance cost.
        $payment = $this->createPayment(12.5);

        $this->execute($observerClass, $payment, $installments + ['card_finance_cost' => 12.5]);

        $this->assertNull($payment->getAdditionalInformation('card_finance_cost'));
    }

    /**
     * @return array
     */
    public function singleInstallmentProvider()
    {
        return [
            'card, one installment'          => [DataAssignObserverCc::class, ['card_installments' => '1']],
            'card, installments not sent'    => [DataAssignObserverCc::class, []],
            'card, zero installments'        => [DataAssignObserverCc::class, ['card_installments' => 0]],
            'vault observer, one installment' => [DataAssignObserverCcVault::class, ['cc_installments' => 1]],
        ];
    }

    /**
     * @dataProvider observerProvider
     *
     * @param string $observerClass
     */
    public function testRemovesClientValueWhenQuoteHasNoFinanceCost($observerClass)
    {
        $payment = $this->createPayment(null);
        $payment->setAdditionalInformation('card_finance_cost', 50);

        $this->execute($observerClass, $payment, ['card_finance_cost' => 99999]);

        $this->assertNull($payment->getAdditionalInformation('card_finance_cost'));
    }

    /**
     * @dataProvider observerProvider
     *
     * @param string $observerClass
     */
    public function testRemovesClientValueWhenPaymentHasNoQuote($observerClass)
    {
        $payment = $this->getMockBuilder(Info::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();

        $this->execute($observerClass, $payment, ['card_finance_cost' => 99999]);

        $this->assertNull($payment->getAdditionalInformation('card_finance_cost'));
    }

    /**
     * @dataProvider observerProvider
     *
     * @param string $observerClass
     */
    public function testIgnoresPaymentWithoutAdditionalData($observerClass)
    {
        $payment = $this->createPayment(12.5);

        $observer = new $observerClass(new CardFinanceCost());
        $observer->execute($this->createEventObserver($payment, new DataObject()));

        $this->assertNull($payment->getAdditionalInformation('card_finance_cost'));
    }

    /**
     * @param string  $observerClass
     * @param Info  $payment
     * @param array $additionalData
     */
    private function execute($observerClass, $payment, array $additionalData)
    {
        $observer = new $observerClass(new CardFinanceCost());
        $observer->execute($this->createEventObserver(
            $payment,
            new DataObject([PaymentInterface::KEY_ADDITIONAL_DATA => $additionalData])
        ));
    }

    /**
     * @param Payment    $payment
     * @param DataObject $data
     *
     * @return Observer
     */
    private function createEventObserver($payment, DataObject $data)
    {
        return new Observer([
            'event' => new Event([
                'data'          => $data,
                'payment_model' => $payment,
            ]),
        ]);
    }

    /**
     * @param float|null $quoteFinanceCost
     *
     * @return Payment|\PHPUnit\Framework\MockObject\MockObject
     */
    private function createPayment($quoteFinanceCost)
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getData'])
            ->getMock();
        $quote->method('getData')->willReturnMap([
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
