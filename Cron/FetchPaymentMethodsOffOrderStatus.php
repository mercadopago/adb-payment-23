<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Cron;

use MercadoPago\AdbPayment\Gateway\Config\ConfigPaymentMethodsOff;

/**
 * CronTab for fetch Payment Methods Off Order Status.
 *
 * Batches, cursor and logs in AbstractFetchOrderStatus.
 */
class FetchPaymentMethodsOffOrderStatus extends AbstractFetchOrderStatus
{
    /**
     * Flag (table flag) with the cursor of the reconciliation.
     */
    public const CURSOR_FLAG_CODE = 'mercadopago_fetch_payment_methods_off_order_status_cursor';

    /**
     * Payment method of the orders reconciled.
     *
     * @return string
     */
    protected function getPaymentMethod(): string
    {
        return ConfigPaymentMethodsOff::METHOD;
    }

    /**
     * Name of the payment method in the logs.
     *
     * @return string
     */
    protected function getLabel(): string
    {
        return 'Payment Methods Off';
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
