<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

// Stand-in for the generated extension interface, used only when generated code is not available.
namespace Magento\Quote\Api\Data;

if (!interface_exists(TotalSegmentExtensionInterface::class)) {
    interface TotalSegmentExtensionInterface extends \Magento\Framework\Api\ExtensionAttributesInterface
    {
        /**
         * @return float|null
         */
        public function getBaseFinanceCostAmount();

        /**
         * @param float $baseFinanceCostAmount
         * @return $this
         */
        public function setBaseFinanceCostAmount($baseFinanceCostAmount);
    }
}
