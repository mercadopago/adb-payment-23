<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Cron;

use MercadoPago\AdbPayment\Gateway\Config\ConfigPse;

/**
 * CronTab for fetch Pse Order Status.
 *
 * Batches, cursor and logs in AbstractFetchOrderStatus.
 */
class FetchPseOrderStatus extends AbstractFetchOrderStatus
{
    /**
     * Flag (table flag) with the cursor of the reconciliation.
     */
    public const CURSOR_FLAG_CODE = 'mercadopago_fetch_pse_order_status_cursor';

    /**
     * Payment method of the orders reconciled.
     *
     * @return string
     */
    protected function getPaymentMethod(): string
    {
        return ConfigPse::METHOD;
    }

    /**
     * Name of the payment method in the logs.
     *
     * @return string
     */
    protected function getLabel(): string
    {
        return 'Pse';
    }

    /**
     * Code of the flag that keeps the cursor.
     *
     * @return string
     */
    protected function getCursorFlagCode(): string
    {
        return self::CURSOR_FLAG_CODE;
    }
}
