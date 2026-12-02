<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Quote\Address\Total;

use Magento\Checkout\Model\Session;
use Magento\Framework\Phrase;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Address\Total\AbstractTotal;
use Magento\Quote\Model\QuoteValidator;
use MercadoPago\AdbPayment\Model\FinanceCost\CardFinanceCost;
use MercadoPago\AdbPayment\Plugin\FinanceCostTotalSegmentBaseAmount;

/**
 * Model for implementing the Finance Cost in Order totals.
 */
class FinanceCost extends AbstractTotal
{
    /**
     * @var Session
     */
    protected $checkoutSession;

    /**
     * @var QuoteValidator
     */
    protected $quoteValidator = null;

    /**
     * @var PaymentInterface
     */
    protected $payment;

    /**
     * @var CardFinanceCost
     */
    protected $cardFinanceCost;

    /**
     * Payment FinanceCost constructor.
     *
     * @param QuoteValidator       $quoteValidator
     * @param Session              $checkoutSession
     * @param PaymentInterface     $payment
     * @param CardFinanceCost      $cardFinanceCost
     */
    public function __construct(
        QuoteValidator $quoteValidator,
        Session $checkoutSession,
        PaymentInterface $payment,
        CardFinanceCost $cardFinanceCost
    ) {
        $this->quoteValidator = $quoteValidator;
        $this->checkoutSession = $checkoutSession;
        $this->payment = $payment;
        $this->cardFinanceCost = $cardFinanceCost;
    }

    /**
     * Collect totals process.
     *
     * @param Quote                       $quote
     * @param ShippingAssignmentInterface $shippingAssignment
     * @param Total                       $total
     *
     * @return $this
     */
    public function collect(
        Quote $quote,
        ShippingAssignmentInterface $shippingAssignment,
        Total $total
    ) {
        parent::collect($quote, $shippingAssignment, $total);

        if (!count($shippingAssignment->getItems())) {
            return $this;
        }

        $financeCost = $quote->getFinanceCostAmount();
        $baseFinanceCost = $quote->getBaseFinanceCostAmount();

        if (($financeCost || $baseFinanceCost)
            && (!$this->cardFinanceCost->appliesToMethod($this->getPaymentMethod($quote))
                || !$this->isCoherentWithTotals($total, $financeCost, $baseFinanceCost))
        ) {
            // Only Mercado Pago card payments carry a finance cost, and it never takes the grand total
            // to zero or below (e.g. after the cart changed): otherwise drop it from the quote too, so
            // the order conversion stays consistent.
            $financeCost = null;
            $baseFinanceCost = null;
            $quote->setFinanceCostAmount(null);
            $quote->setBaseFinanceCostAmount(null);
        }

        $total->setFinanceCostAmount($financeCost);
        $total->setBaseFinanceCostAmount($baseFinanceCost);

        $total->setTotalAmount('finance_cost_amount', $financeCost);
        $total->setBaseTotalAmount('base_finance_cost_amount', $baseFinanceCost);

        $total->setGrandTotal((float) $total->getGrandTotal());
        $total->setBaseGrandTotal((float) $total->getBaseGrandTotal());

        return $this;
    }

    /**
     * Get the quote payment method code, if any.
     *
     * @param Quote $quote
     *
     * @return string|null
     */
    private function getPaymentMethod(Quote $quote)
    {
        $payment = $quote->getPayment();

        return $payment ? $payment->getMethod() : null;
    }

    /**
     * Whether the finance cost is coherent with the totals collected before it.
     *
     * Runs after the other quote collectors (see etc/sales.xml), so the total amounts hold the
     * order amount without finance cost. The base finance cost must follow the same rule as
     * FinanceCostManagement, and the grand total must stay above zero in both currencies.
     *
     * @param Total $total
     * @param mixed $financeCost
     * @param mixed $baseFinanceCost
     *
     * @return bool
     */
    protected function isCoherentWithTotals(Total $total, $financeCost, $baseFinanceCost)
    {
        $amount = (float) $total->getGrandTotal() + $this->sumOtherAmounts($total->getAllTotalAmounts());
        $baseAmount = (float) $total->getBaseGrandTotal()
            + $this->sumOtherAmounts($total->getAllBaseTotalAmounts());

        return $this->cardFinanceCost->isCoherent($baseFinanceCost, $baseAmount)
            && is_numeric($financeCost)
            && round($amount + (float) $financeCost, 2) > 0
            && round($baseAmount + (float) $baseFinanceCost, 2) > 0;
    }

    /**
     * Sum the collected total amounts, leaving the finance cost out.
     *
     * @param array $amounts
     *
     * @return float
     */
    private function sumOtherAmounts(array $amounts)
    {
        unset($amounts['finance_cost_amount'], $amounts['base_finance_cost_amount']);

        return (float) array_sum($amounts);
    }

    /**
     * Clear Values.
     *
     * @param Total $total
     */
    protected function clearValues(Total $total)
    {
        $total->setTotalAmount('subtotal', 0);
        $total->setBaseTotalAmount('subtotal', 0);
        $total->setTotalAmount('tax', 0);
        $total->setBaseTotalAmount('tax', 0);
        $total->setTotalAmount('discount_tax_compensation', 0);
        $total->setBaseTotalAmount('discount_tax_compensation', 0);
        $total->setTotalAmount('shipping_discount_tax_compensation', 0);
        $total->setBaseTotalAmount('shipping_discount_tax_compensation', 0);
        $total->setSubtotalInclTax(0);
        $total->setBaseSubtotalInclTax(0);
    }

    /**
     * Assign subtotal amount and label to address object.
     *
     * @param Quote $quote
     * @param Total $total
     *
     * @return array
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function fetch(
        Quote $quote,
        Total $total
    ) {
        $result = null;
        $financeCost = $quote->getFinanceCostAmount();
        $labelByFinanceCost = $this->getLabelByFinanceCost($financeCost);

        if ($financeCost) {
            $result = [
                'code'  => $this->getCode(),
                'title' => $labelByFinanceCost,
                'value' => $financeCost,
                // Exposed by Plugin\FinanceCostTotalSegmentBaseAmount for the installment calculation.
                FinanceCostTotalSegmentBaseAmount::BASE_VALUE => $quote->getBaseFinanceCostAmount(),
            ];
        }

        return $result;
    }

    /**
     * Get Subtotal label.
     *
     * @return Phrase
     */
    public function getLabel()
    {
        return __('Finance Cost');
    }

    /**
     * Get Subtotal label by Finance Cost.
     *
     * @param float $financeCost
     *
     * @return Phrase
     */
    public function getLabelByFinanceCost($financeCost)
    {
        if ($financeCost >= 0) {
            return __('Finance Cost');
        }

        return __('Discount for payment at sight');
    }
}
