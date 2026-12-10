<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\MPApi;

use Exception;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * Expires a Checkout Pro preference on Mercado Pago, so that it can no longer be paid.
 *
 * The only implementation of the request: the cancellation cron calls it after its commit, with the credential
 * of the order's environment and the limits of the payment queries; PaymentExpiration (the order_cancel_after
 * observer outside the cron and the CLI command) calls it with the current credential and the checkout limits.
 * Same class name as the newer-Magento module.
 */
class PreferenceExpiration
{
    /**
     * Preference path.
     */
    public const PREFERENCES_PATH = '/checkout/preferences/';

    /**
     * @var PaymentLookup
     */
    protected $paymentLookup;

    /**
     * @var Json
     */
    protected $json;

    /**
     * @var DateTime
     */
    protected $date;

    /**
     * @param PaymentLookup $paymentLookup
     * @param Json          $json
     * @param DateTime      $date
     */
    public function __construct(PaymentLookup $paymentLookup, Json $json, DateTime $date)
    {
        $this->paymentLookup = $paymentLookup;
        $this->json = $json;
        $this->date = $date;
    }

    /**
     * Expire the preference (expires true, expiration_date_to today in GMT).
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
            self::PREFERENCES_PATH.rawurlencode($preferenceId),
            $this->json->serialize([
                'expires'            => true,
                'expiration_date_to' => $this->date->gmtDate('Y-m-d'),
            ]),
            $headers,
            $clientConfigs
        );
    }
}
