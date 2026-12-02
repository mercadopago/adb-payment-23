<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Api;

use Exception;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Payment\Model\Method\Logger;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\CartTotalRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use MercadoPago\AdbPayment\Api\Data\FinanceCostInterface;
use MercadoPago\AdbPayment\Api\Data\RulesForFinanceCostInterface;
use MercadoPago\AdbPayment\Api\FinanceCostManagementInterface;
use MercadoPago\AdbPayment\Gateway\Config\Config as MpConfig;
use MercadoPago\AdbPayment\Model\FinanceCost\CardFinanceCost;

/**
 * Model for application of Financing Cost in Order totals.
 */
class FinanceCostManagement implements FinanceCostManagementInterface
{
    /**
     * Highest finance cost accepted from the checkout, as a multiple of the amount it applies to.
     *
     * The installment total comes from the client, so only coherent values are stored: the finance
     * cost must be greater than minus the amount (a total above zero) and at most this multiple of it.
     * Anything else is discarded. The charged amount never depends on this value.
     */
    public const MAX_FINANCE_COST_RATIO = 3;

    /**
     * Tolerance used when comparing amounts that were rounded by the checkout.
     */
    public const AMOUNT_TOLERANCE = 0.01;

    /**
     * @var CartRepositoryInterface
     */
    protected $quoteCartRepository;

    /**
     * @var CartTotalRepositoryInterface
     */
    protected $quoteTotalRepository;

    /**
     * @var MpConfig
     */
    protected $mpConfig;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * FinanceCostManagement constructor.
     *
     * @param CartRepositoryInterface      $quoteCartRepository
     * @param CartTotalRepositoryInterface $quoteTotalRepository
     * @param MpConfig                     $mpConfig
     * @param Logger                       $logger
     */
    public function __construct(
        CartRepositoryInterface $quoteCartRepository,
        CartTotalRepositoryInterface $quoteTotalRepository,
        MpConfig $mpConfig,
        Logger $logger
    ) {
        $this->quoteCartRepository = $quoteCartRepository;
        $this->quoteTotalRepository = $quoteTotalRepository;
        $this->mpConfig = $mpConfig;
        $this->logger = $logger;
    }

    /**
     * Create Vault Card Id.
     *
     * @param int                          $cartId
     * @param FinanceCostInterface         $userSelect
     * @param RulesForFinanceCostInterface $rules
     *
     * @throws CouldNotSaveException
     * @throws NoSuchEntityException
     *
     * @return array
     */
    public function saveFinanceCost(
        $cartId,
        FinanceCostInterface $userSelect,
        RulesForFinanceCostInterface $rules
    ) {

        if ($rules->getPaymentMethod() === 'mercadopago_adbpayment_twocc'){
            return $this->saveFinanceCostTwoCc($cartId, $userSelect, $rules);
        }

        $calculate = [];
        $quoteCart = $this->quoteCartRepository->getActive($cartId);

        if (!$quoteCart->getItemsCount()) {
            throw new NoSuchEntityException(__('Cart %1 doesn\'t contain products', $cartId));
        }

        $quoteTotal = $this->quoteTotalRepository->get($cartId);
        $storeId = $quoteCart->getData(CartInterface::KEY_STORE_ID);

        $grandTotal = $this->mpConfig->formatPrice($quoteTotal->getBaseGrandTotal(), $storeId);
        $grandTotal -= $quoteCart->getData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT);
        $installment = $userSelect->getSelectedInstallment();
        $totalAmount = $this->mpConfig->formatPrice($rules->getTotalAmount(), $storeId);
        $financeCost = $totalAmount - $grandTotal;

        if ($installment <= 1) {
            $financeCost = null;
        } elseif (!$this->isCoherentFinanceCost($financeCost, $grandTotal)) {
            $this->logger->debug(['Discarded incoherent finance cost' => ['cart_id' => $cartId]]);
            $financeCost = null;
        }

        try {
            $this->syncPaymentMethod($quoteCart, $rules->getPaymentMethod());
            $this->setQuoteFinanceCost($quoteCart, $financeCost, $storeId);
            $this->quoteCartRepository->save($quoteCart);
        } catch (Exception $e) {
            $this->logger->debug(['Error to save finance cost' => $e->getMessage()]);
            throw new CouldNotSaveException(__('It was not possible to save on the installment cost amount'));
        }

        $calculate = [
            'finance_cost' => [
                'installment'   => $installment,
                'finance_cost'  => $financeCost,
                'grand_total'   => $grandTotal,
            ],
        ];

        return $calculate;
    }

    public function saveFinanceCostTwoCc(
        $cartId,
        FinanceCostInterface $userSelect,
        RulesForFinanceCostInterface $rules
    ) {

        if(!$userSelect->getSelectedInstallment()){
            return;
        }

        $calculate = [];
        $quoteCart = $this->quoteCartRepository->getActive($cartId);

        if (!$quoteCart->getItemsCount()) {
            throw new NoSuchEntityException(__('Cart %1 doesn\'t contain products', $cartId));
        }

        $quoteTotal = $this->quoteTotalRepository->get($cartId);
        $storeId = $quoteCart->getData(CartInterface::KEY_STORE_ID);

        $grandTotal = $this->mpConfig->formatPrice($quoteTotal->getBaseGrandTotal(), $storeId);
        $cardAmount = $this->mpConfig->formatPrice($rules->getCardAmount(), $storeId);
        $installment = $userSelect->getSelectedInstallment();
        $totalAmount = $this->mpConfig->formatPrice($rules->getTotalAmount(), $storeId);
        $orderAmount = $grandTotal - (float) $quoteCart->getData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT);
        $cardFinanceCost = $totalAmount - $cardAmount;

        if ($installment <= 1) {
            // Same rule as the single card flow: no finance cost for a single installment.
            $cardFinanceCost = 0.0;
        } elseif ($cardAmount > $orderAmount + self::AMOUNT_TOLERANCE
            || !$this->isCoherentFinanceCost($cardFinanceCost, $cardAmount)
        ) {
            $this->logger->debug(['Discarded incoherent finance cost' => ['cart_id' => $cartId]]);
            $cardFinanceCost = 0.0;
        }

        $financeCost = $cardFinanceCost;

        if($rules->getCardIndex() !== 0){
            $financeCost = $cardFinanceCost + $quoteCart->getData(FinanceCostInterface::FIRST_CARD_AMOUNT);
        }

        // Each card cost is bounded by its own amount; the cost applied to the order must also be
        // coherent with the order amount, so that the grand total always stays above zero.
        // When it is not, this card cost is discarded and, if needed, the first card cost too.
        if (!$this->isCoherentFinanceCost($financeCost, $orderAmount)) {
            $this->logger->debug(['Discarded incoherent finance cost' => ['cart_id' => $cartId]]);
            $financeCost = $rules->getCardIndex() !== 0
                ? (float) $quoteCart->getData(FinanceCostInterface::FIRST_CARD_AMOUNT)
                : 0.0;

            if (!$this->isCoherentFinanceCost($financeCost, $orderAmount)) {
                $financeCost = 0.0;
            }
        }

        try {
            $this->syncPaymentMethod($quoteCart, $rules->getPaymentMethod());
            $quoteCart->setData(
                $rules->getCardIndex() === 0 ? FinanceCostInterface::FIRST_CARD_AMOUNT : FinanceCostInterface::SECOND_CARD_AMOUNT, $financeCost
            );
            $this->setQuoteFinanceCost($quoteCart, $financeCost, $storeId);
            $this->quoteCartRepository->save($quoteCart);
        } catch (Exception $e) {
            $this->logger->debug(['Error to save finance cost' => $e->getMessage()]);
            throw new CouldNotSaveException(__('It was not possible to save on the installment cost amount'));
        }

        $calculate = [
            'finance_cost' => [
                'installment'   => $installment,
                'finance_cost'  => $financeCost,
                'grand_total'   => $grandTotal,
            ],
        ];

        return $calculate;
    }

    /**
     * Keep the quote payment method in line with the card method the finance cost is for.
     *
     * The totals collector only applies the finance cost while the quote payment method is empty or a
     * Mercado Pago card method. A method saved earlier (e.g. after a failed Pix or Checkout Pro attempt)
     * would otherwise drop the cost just calculated. The method placed with the order still decides:
     * when it is not a card method, the collector drops the cost again.
     *
     * @param CartInterface $quoteCart
     * @param string|null   $method    Payment method sent with the finance cost rules.
     *
     * @return void
     */
    private function syncPaymentMethod($quoteCart, $method)
    {
        if (!method_exists($quoteCart, 'getPayment') || !$quoteCart->getPayment()) {
            return;
        }

        $payment = $quoteCart->getPayment();
        $currentMethod = $payment->getMethod();

        if (in_array($method, CardFinanceCost::CARD_METHODS, true)) {
            if ($currentMethod !== $method) {
                $payment->setMethod($method);
            }

            return;
        }

        // The saved card checkout sends no method: only clear a method that is not a card method.
        if (($method === null || $method === '')
            && $currentMethod !== null
            && $currentMethod !== ''
            && !in_array($currentMethod, CardFinanceCost::CARD_METHODS, true)
        ) {
            $payment->setMethod(null);
        }
    }

    /**
     * Store the finance cost, computed in base currency, in the quote base and quote currency fields.
     *
     * @param CartInterface $quoteCart
     * @param float|null    $baseFinanceCost
     * @param int|null      $storeId
     *
     * @return void
     */
    private function setQuoteFinanceCost($quoteCart, $baseFinanceCost, $storeId)
    {
        $financeCost = $baseFinanceCost;

        if ($baseFinanceCost !== null) {
            $rate = (float) $quoteCart->getData('base_to_quote_rate');
            $financeCost = $rate > 0
                ? $this->mpConfig->formatPrice($baseFinanceCost * $rate, $storeId)
                : $baseFinanceCost;
        }

        $quoteCart->setData(FinanceCostInterface::FINANCE_COST_AMOUNT, $financeCost);
        $quoteCart->setData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT, $baseFinanceCost);
    }

    /**
     * Whether a finance cost computed from client data is coherent with the amount it applies to.
     *
     * The module has no server-side installments lookup, so the client-supplied installment total
     * is only accepted when it is above zero and the cost is at most MAX_FINANCE_COST_RATIO times
     * the amount. A negative cost (discount for payment at sight) is valid.
     *
     * @param float $financeCost
     * @param float $amount
     *
     * @return bool
     */
    private function isCoherentFinanceCost($financeCost, $amount)
    {
        $financeCost = (float) $financeCost;
        $amount = (float) $amount;

        if (!is_finite($financeCost) || !is_finite($amount) || $amount <= 0) {
            return false;
        }

        return $financeCost > -$amount && $financeCost <= $amount * self::MAX_FINANCE_COST_RATIO;
    }
}
