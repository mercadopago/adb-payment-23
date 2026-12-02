<?php

namespace Tests\Unit\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use MercadoPago\AdbPayment\Api\Data\FinanceCostInterface;
use MercadoPago\AdbPayment\Observer\CovertFinanceCostToOrderObserver;
use PHPUnit\Framework\TestCase;

class CovertFinanceCostToOrderObserverTest extends TestCase
{
    /**
     * @return array
     */
    public function cardInInstallmentsProvider()
    {
        return [
            'card'               => ['mercadopago_adbpayment_cc', ['card_installments' => '3']],
            'vault'              => ['mercadopago_adbpayment_cc_vault', ['card_installments' => '6']],
            'vault (legacy key)' => ['mercadopago_adbpayment_cc_vault', ['cc_installments' => '6']],
            'two cards'          => [
                'mercadopago_adbpayment_twocc',
                ['card_0_installments' => '1', 'card_1_installments' => '2'],
            ],
        ];
    }

    /**
     * @dataProvider cardInInstallmentsProvider
     *
     * @param string $method
     * @param array  $additionalInformation
     */
    public function testRecordsFinanceCostForCardPaymentInInstallments($method, array $additionalInformation)
    {
        $order = $this->execute($method, $additionalInformation, 62.5, 12.5);

        $this->assertEquals(62.5, $order->getData(FinanceCostInterface::FINANCE_COST_AMOUNT));
        $this->assertEquals(12.5, $order->getData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT));
        $this->assertEquals(500.00, $order->getGrandTotal());
        $this->assertEquals(100.00, $order->getBaseGrandTotal());
    }

    /**
     * @return array
     */
    public function otherPaymentProvider()
    {
        return [
            'single installment' => ['mercadopago_adbpayment_cc', ['card_installments' => '1']],
            'vault at sight'     => ['mercadopago_adbpayment_cc_vault', ['card_installments' => '1']],
            'two cards at sight' => ['mercadopago_adbpayment_twocc', ['card_0_installments' => '1']],
            'other method'       => ['checkmo', ['card_installments' => '3']],
            'free method'        => ['free', []],
        ];
    }

    /**
     * @dataProvider otherPaymentProvider
     *
     * @param string $method
     * @param array  $additionalInformation
     */
    public function testRemovesFinanceCostFromOtherPayments($method, array $additionalInformation)
    {
        $order = $this->execute($method, $additionalInformation, 62.5, 12.5);

        $this->assertNull($order->getData(FinanceCostInterface::FINANCE_COST_AMOUNT));
        $this->assertNull($order->getData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT));
        // The quote grand total included the finance cost: the order amount never does.
        $this->assertEquals(500.00, $order->getGrandTotal());
        $this->assertEquals(100.00, $order->getBaseGrandTotal());
    }

    public function testKeepsGrandTotalWithoutFinanceCost()
    {
        $order = $this->execute('mercadopago_adbpayment_cc', ['card_installments' => '3'], null, null, 500.00, 100.00);

        $this->assertNull($order->getData(FinanceCostInterface::FINANCE_COST_AMOUNT));
        $this->assertEquals(500.00, $order->getGrandTotal());
        $this->assertEquals(100.00, $order->getBaseGrandTotal());
    }

    /**
     * @param string     $method
     * @param array      $additionalInformation
     * @param float|null $financeCost
     * @param float|null $baseFinanceCost
     * @param float|null $grandTotal
     * @param float|null $baseGrandTotal
     *
     * @return Order
     */
    private function execute(
        $method,
        array $additionalInformation,
        $financeCost,
        $baseFinanceCost,
        $grandTotal = null,
        $baseGrandTotal = null
    ) {
        $payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMethod', 'getAdditionalInformation'])
            ->getMock();
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            function ($key) use ($additionalInformation) {
                return isset($additionalInformation[$key]) ? $additionalInformation[$key] : null;
            }
        );

        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getPayment'])
            ->getMock();
        $order->method('getPayment')->willReturn($payment);
        $order->setGrandTotal($grandTotal !== null ? $grandTotal : 500.00 + (float) $financeCost);
        $order->setBaseGrandTotal($baseGrandTotal !== null ? $baseGrandTotal : 100.00 + (float) $baseFinanceCost);

        $quote = new DataObject([
            FinanceCostInterface::FINANCE_COST_AMOUNT      => $financeCost,
            FinanceCostInterface::BASE_FINANCE_COST_AMOUNT => $baseFinanceCost,
        ]);

        (new CovertFinanceCostToOrderObserver())->execute(
            new Observer(['event' => new Event(['order' => $order, 'quote' => $quote])])
        );

        return $order;
    }
}
