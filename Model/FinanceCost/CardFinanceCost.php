<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\FinanceCost;

use Magento\Payment\Model\InfoInterface;
use Magento\Quote\Model\Quote\Payment as QuotePayment;
use MercadoPago\AdbPayment\Api\Data\FinanceCostInterface;
use MercadoPago\AdbPayment\Model\Api\FinanceCostManagement;

/**
 * Keeps the card finance cost stored in the payment additional information coherent.
 *
 * The checkout sends the card finance cost in the payment additional data, and it is
 * displayed on the success page, order emails and order view. It is never trusted as is: it is
 * taken from the values FinanceCostManagement validated and stored in the quote (base currency).
 */
class CardFinanceCost
{
    /**
     * Mercado Pago card methods that apply a finance cost.
     */
    public const CARD_METHODS = [
        'mercadopago_adbpayment_cc',
        'mercadopago_adbpayment_cc_vault',
        'mercadopago_adbpayment_twocc',
    ];

    /**
     * Whether a finance cost can apply to the quote payment method.
     *
     * An empty method is accepted: while the shopper picks the installments the method may not
     * have been saved on the quote yet.
     *
     * @param string|null $method
     *
     * @return bool
     */
    public function appliesToMethod($method)
    {
        return $method === null || $method === '' || in_array($method, self::CARD_METHODS, true);
    }

    /**
     * Additional information keys of the installments of a single card payment.
     *
     * The card method stores card_installments (saved cards included, see DataAssignObserverCc);
     * cc_installments is only kept for the DataAssignObserverCcVault keys.
     */
    public const CARD_INSTALLMENTS_KEYS = ['card_installments', 'cc_installments'];

    /**
     * Replace the card finance cost with the finance cost stored in the quote.
     *
     * Same rule as FinanceCostManagement: a single installment has no finance cost.
     *
     * @param InfoInterface $payment
     * @param string        $key              Additional information key of the card finance cost.
     * @param string[]      $installmentsKeys Additional information keys of the installments.
     *
     * @return void
     */
    public function assignFromQuote(
        InfoInterface $payment,
        $key,
        array $installmentsKeys = self::CARD_INSTALLMENTS_KEYS
    ) {
        $financeCost = null;

        if ($payment instanceof QuotePayment
            && $payment->getQuote()
            && $this->isInInstallments($payment, $installmentsKeys)
        ) {
            // Base currency: the info blocks display it with PriceCurrencyInterface::convertAndFormat().
            $financeCost = $payment->getQuote()->getData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT);
        }

        if (!is_numeric($financeCost) || (float) $financeCost === 0.0) {
            $payment->unsAdditionalInformation($key);

            return;
        }

        $payment->setAdditionalInformation($key, (float) $financeCost);
    }

    /**
     * Replace each card finance cost of the two-card flow with the value stored in the quote.
     *
     * FinanceCostManagement stores the first card cost in first_card_amount and the cost of both
     * cards in second_card_amount, so card 0 is first_card_amount and card 1 is
     * second_card_amount - first_card_amount. A card cost sent by the checkout that does not match
     * the stored value (within AMOUNT_TOLERANCE) is removed.
     *
     * @param InfoInterface $payment
     * @param string[]      $keys    Additional information keys of the card finance costs, by card index.
     *
     * @return void
     */
    public function assignTwoCardsFromQuote(InfoInterface $payment, array $keys)
    {
        $quote = $payment instanceof QuotePayment ? $payment->getQuote() : null;
        $firstCard = $quote ? $quote->getData(FinanceCostInterface::FIRST_CARD_AMOUNT) : null;
        $bothCards = $quote ? $quote->getData(FinanceCostInterface::SECOND_CARD_AMOUNT) : null;
        $quoteFinanceCost = $quote ? $quote->getData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT) : null;

        // The card costs must add up to the finance cost applied to the quote (the cost of both cards,
        // or of the first card while only it is set). When the quote cost was cleared or changed
        // afterwards (e.g. by the totals collector), none of the card costs is kept.
        $appliedCost = is_numeric($bothCards) ? $bothCards : $firstCard;

        if (!is_numeric($quoteFinanceCost)
            || !is_numeric($appliedCost)
            || round(abs((float) $quoteFinanceCost - (float) $appliedCost), 2) > FinanceCostManagement::AMOUNT_TOLERANCE
        ) {
            foreach ($keys as $key) {
                $payment->unsAdditionalInformation($key);
            }

            return;
        }

        $storedCosts = [
            0 => is_numeric($firstCard) ? (float) $firstCard : null,
            1 => is_numeric($firstCard) && is_numeric($bothCards) ? (float) $bothCards - (float) $firstCard : null,
        ];

        foreach ($keys as $index => $key) {
            $financeCost = $payment->getAdditionalInformation($key);

            if ($financeCost === null) {
                continue;
            }

            $storedCost = isset($storedCosts[$index]) ? $storedCosts[$index] : null;

            if ($storedCost === null
                || !is_numeric($financeCost)
                || round(abs((float) $financeCost - $storedCost), 2) > FinanceCostManagement::AMOUNT_TOLERANCE
            ) {
                $payment->unsAdditionalInformation($key);

                continue;
            }

            $payment->setAdditionalInformation($key, round($storedCost, 4));
        }
    }

    /**
     * Whether the payment is in more than one installment.
     *
     * @param InfoInterface $payment
     * @param string[]      $installmentsKeys
     *
     * @return bool
     */
    private function isInInstallments(InfoInterface $payment, array $installmentsKeys)
    {
        foreach ($installmentsKeys as $installmentsKey) {
            if ((int) $payment->getAdditionalInformation($installmentsKey) > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a finance cost is coherent with the amount it applies to.
     *
     * Same rule as FinanceCostManagement: finite, greater than minus the amount and at most
     * FinanceCostManagement::MAX_FINANCE_COST_RATIO times the amount.
     *
     * @param mixed $financeCost
     * @param mixed $amount
     *
     * @return bool
     */
    public function isCoherent($financeCost, $amount)
    {
        if (!is_numeric($financeCost) || !is_numeric($amount)) {
            return false;
        }

        $financeCost = (float) $financeCost;
        $amount = (float) $amount;

        if (!is_finite($financeCost) || !is_finite($amount) || $amount <= 0) {
            return false;
        }

        return $financeCost > -$amount
            && $financeCost <= $amount * FinanceCostManagement::MAX_FINANCE_COST_RATIO;
    }
}
