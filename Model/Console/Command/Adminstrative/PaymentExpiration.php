<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Console\Command\Adminstrative;

use Exception;
use Magento\Framework\App\State;
use Magento\Payment\Model\Method\Logger;
use MercadoPago\AdbPayment\Gateway\Config\Config as MercadoPagoConfig;
use MercadoPago\AdbPayment\Model\Console\Command\AbstractModel;
use MercadoPago\AdbPayment\Model\MPApi\PreferenceExpiration;

/**
 * Model Command Line for payment expiration in Mercado Pago.
 *
 * Used by the order_cancel_after observer (outside the cancellation cron) and by the CLI command. The request
 * is PreferenceExpiration's, with the current credential of the store and the checkout limits
 * (Config::getClientConfigs()).
 */
class PaymentExpiration extends AbstractModel
{
    /**
     * @var State
     */
    protected $state;

    /**
     * @var MercadoPagoConfig
     */
    protected $mercadopagoConfig;

    /**
     * @var PreferenceExpiration
     */
    protected $preferenceExpiration;

    /**
     * @param Logger               $logger
     * @param State                $state
     * @param MercadoPagoConfig    $mercadopagoConfig
     * @param PreferenceExpiration $preferenceExpiration
     */
    public function __construct(
        Logger $logger,
        State $state,
        MercadoPagoConfig $mercadopagoConfig,
        PreferenceExpiration $preferenceExpiration
    ) {
        parent::__construct(
            $logger
        );
        $this->state = $state;
        $this->mercadopagoConfig = $mercadopagoConfig;
        $this->preferenceExpiration = $preferenceExpiration;
    }

    /**
     * Command Fetch.
     *
     * @param string   $paymentId
     * @param int|null $storeId
     *
     * @return void
     */
    public function expire($paymentId, $storeId = 0)
    {
        $this->writeln('Init Expire Payment');
        $expire = $this->setExpiration($paymentId, $storeId);

        if ($expire === true) {
            $this->writeln('The payment has expired');
        }

        if ($expire === false) {
            $this->writeln('The payment has not expired');
        }

        $this->writeln(__('Finished'));
    }

    /**
     * Get Validate Credentials.
     *
     * @param string   $paymentId
     * @param int|null $storeId
     *
     * @return bool
     */
    public function setExpiration($paymentId, $storeId): bool
    {
        try {
            $this->preferenceExpiration->expire(
                (string) $paymentId,
                $this->mercadopagoConfig->getClientHeaders($storeId),
                $this->mercadopagoConfig->getClientConfigs()
            );

            return true;
        } catch (Exception $exc) {
            $this->logger->debug(['error' => $exc->getMessage()]);
        }

        return false;
    }
}
