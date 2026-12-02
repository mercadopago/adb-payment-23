<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Plugin;

use Magento\Framework\DataObject;
use Magento\Payment\Model\Method\Free;
use Magento\Quote\Api\Data\CartInterface;
use MercadoPago\AdbPayment\Api\Data\FinanceCostInterface;

/**
 * Keeps the zero-total (Free) payment method unavailable while the quote has a finance cost.
 *
 * The finance cost only exists for Mercado Pago card payments and is removed from the order grand
 * total when the order is placed, so a quote total that includes it is never a free order.
 */
class FreeMethodFinanceCost
{
    /**
     * After Is Available.
     *
     * @param Free               $subject
     * @param bool               $result
     * @param CartInterface|null $quote
     *
     * @return bool
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterIsAvailable(Free $subject, $result, CartInterface $quote = null)
    {
        if (!$result || !$quote instanceof DataObject) {
            return $result;
        }

        if ((float) $quote->getData(FinanceCostInterface::FINANCE_COST_AMOUNT) !== 0.0
            || (float) $quote->getData(FinanceCostInterface::BASE_FINANCE_COST_AMOUNT) !== 0.0
        ) {
            return false;
        }

        return $result;
    }
}
