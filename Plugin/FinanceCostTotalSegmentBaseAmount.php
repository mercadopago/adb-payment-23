<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Plugin;

use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Quote\Api\Data\TotalSegmentInterface;
use Magento\Quote\Model\Cart\TotalsConverter;

/**
 * Add the finance cost in base currency to the finance cost total segment.
 *
 * The segment value is in quote currency, for display, and rounded in that currency. The checkout
 * computes the installments on the base grand total, so it needs the exact cost in base currency too:
 * it is exposed in the segment extension attribute base_finance_cost_amount.
 */
class FinanceCostTotalSegmentBaseAmount
{
    /**
     * Code of the finance cost total segment.
     */
    public const SEGMENT_CODE = 'finance_cost_amount';

    /**
     * Key of the base currency amount in the total fetched by the finance cost collector.
     */
    public const BASE_VALUE = 'base_value';

    /**
     * @var ExtensionAttributesFactory
     */
    private $extensionAttributesFactory;

    /**
     * @param ExtensionAttributesFactory $extensionAttributesFactory
     */
    public function __construct(ExtensionAttributesFactory $extensionAttributesFactory)
    {
        $this->extensionAttributesFactory = $extensionAttributesFactory;
    }

    /**
     * Set the base finance cost on the finance cost segment.
     *
     * @param TotalsConverter $subject
     * @param array           $totalSegments
     * @param array           $addressTotals
     *
     * @return array
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterProcess(TotalsConverter $subject, $totalSegments, $addressTotals = [])
    {
        $code = self::SEGMENT_CODE;

        if (!is_array($totalSegments)
            || !isset($totalSegments[$code])
            || !is_array($addressTotals)
            || !isset($addressTotals[$code])
        ) {
            return $totalSegments;
        }

        $baseValue = $addressTotals[$code]->getData(self::BASE_VALUE);

        if ($baseValue === null || !is_numeric($baseValue) || !is_finite((float) $baseValue)) {
            return $totalSegments;
        }

        $segment = $totalSegments[$code];
        $attributes = $segment->getExtensionAttributes()
            ?: $this->extensionAttributesFactory->create(TotalSegmentInterface::class);
        $attributes->setBaseFinanceCostAmount((float) $baseValue);
        $segment->setExtensionAttributes($attributes);

        return $totalSegments;
    }
}
