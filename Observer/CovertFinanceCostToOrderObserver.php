<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MercadoPago\AdbPayment\Api\Data\FinanceCostInterface;

/**
 * Observer Class from Covert Finance Cost To Order.
 */
class CovertFinanceCostToOrderObserver implements ObserverInterface
{
    /**
     * Card methods that apply a finance cost, with the additional information keys of their installments.
     *
     * Saved-card (vault) payments are assigned by DataAssignObserverCc, because Magento\Vault's
     * assignData() dispatches the card method event, so they store card_installments too
     * (cc_installments is only kept for the DataAssignObserverCcVault keys).
     */
    public const CARD_METHOD_INSTALLMENTS = [
        'mercadopago_adbpayment_cc'       => ['card_installments'],
        'mercadopago_adbpayment_cc_vault' => ['card_installments', 'cc_installments'],
        'mercadopago_adbpayment_twocc'    => ['card_0_installments', 'card_1_installments'],
    ];

    /**
     * Excecute convert finance cost.
     *
     * The quote grand total includes the finance cost, while the amount charged must not (Mercado
     * Pago applies the installment cost itself), so it is always removed from the order grand total.
     * The finance cost is only recorded on the order for Mercado Pago card payments in installments.
     *
     * @param Observer $observer
     *
     * @return void
     */
    public function execute(Observer $observer)
    {
        /* @var \Magento\Sales\Model\Order $order */
        $order = $observer->getEvent()->getData('order');
        /* @var \Magento\Quote\Model\Quote $quote */
        $quote = $observer->getEvent()->getData('quote');

        $financeCost = $quote->getData(FinanceCostInterface::FINANCE_COST_AMOUNT);
        $baseFinanceCost = $quote->getData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT);

        $order->setBaseGrandTotal($order->getBaseGrandTotal() - (float) $baseFinanceCost);
        $order->setGrandTotal($order->getGrandTotal() - (float) $financeCost);

        if (!$this->isCardPaymentInInstallments($order->getPayment())) {
            $financeCost = null;
            $baseFinanceCost = null;
        }

        $order->setData(FinanceCostInterface::FINANCE_COST_AMOUNT, $financeCost);
        $order->setData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT, $baseFinanceCost);
    }

    /**
     * Whether the payment is a Mercado Pago card payment with more than one installment.
     *
     * @param \Magento\Payment\Model\InfoInterface|null $payment
     *
     * @return bool
     */
    private function isCardPaymentInInstallments($payment)
    {
        $cardMethods = self::CARD_METHOD_INSTALLMENTS;

        if (!$payment || !isset($cardMethods[$payment->getMethod()])) {
            return false;
        }

        foreach ($cardMethods[$payment->getMethod()] as $installmentsKey) {
            if ((int) $payment->getAdditionalInformation($installmentsKey) > 1) {
                return true;
            }
        }

        return false;
    }
}
