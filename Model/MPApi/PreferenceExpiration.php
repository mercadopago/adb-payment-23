<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\MPApi;

use Exception;

/**
 * Expires a Checkout Pro preference on Mercado Pago, so that it can no longer be paid.
 *
 * The only implementation of the request: the cancellation cron calls it after its commit, with the credential
 * of the order's environment and the limits of the payment queries; PaymentExpiration (the order_cancel_after
 * observer outside the cron and the CLI command) calls it with the current credential and the checkout limits.
 * Same class name as the newer-Magento module.
 *
 * It uses PUT /checkout/preferences/{id}/expire, which expired the preferences created through Asgard (the ones
 * of the module) and the common ones in the tests with a seller credential. The PUT of expires and
 * expiration_date_to on /checkout/preferences/{id} answers HTTP 401 not_allow_list for the preferences created
 * through Asgard (PSW-5148), so it is not used.
 */
class PreferenceExpiration
{
    /**
     * Preference path.
     */
    public const PREFERENCES_PATH = '/checkout/preferences/';

    /**
     * Action that expires the preference, after its id.
     */
    public const EXPIRE_ACTION = '/expire';

    /**
     * @var PaymentLookup
     */
    protected $paymentLookup;

    /**
     * @param PaymentLookup $paymentLookup
     */
    public function __construct(PaymentLookup $paymentLookup)
    {
        $this->paymentLookup = $paymentLookup;
    }

    /**
     * Expire the preference now (PUT without body on its /expire action).
     *
     * @param string     $preferenceId
     * @param array      $headers       client headers with the credential chosen by the caller
     * @param array|null $clientConfigs time limits; null uses Config::getPaymentQueryClientConfigs()
     *
     * @throws Exception when the request fails or Mercado Pago does not accept it
     *
     * @return void
     */
    public function expire(string $preferenceId, array $headers, ?array $clientConfigs = null): void
    {
        $this->paymentLookup->put(
            self::PREFERENCES_PATH.rawurlencode($preferenceId).self::EXPIRE_ACTION,
            '',
            $headers,
            $clientConfigs
        );
    }
}
