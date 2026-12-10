<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Order;

use Exception;
use Magento\Sales\Model\Order;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Model\MPApi\PaymentLookup;
use UnexpectedValueException;

/**
 * Decide, from Mercado Pago, whether an expired order can be canceled.
 *
 * Shared by the expiration crons and called before any change to the order or its payment. The payments
 * are found through the order's current preference (sales_order.ext_order_id) and only payments whose
 * external_reference is the order increment id are accepted. Any doubt preserves the order. The
 * messages are the same codes used by the WooCommerce plugin.
 */
class CancellationVerifier
{
    /**
     * Decision value - the order can be canceled.
     */
    public const VALUE_ALLOWED = 'allowed';

    /**
     * Decision value - the order must be kept.
     */
    public const VALUE_PRESERVED = 'preserved';

    public const MESSAGE_MISSING_IDENTIFIER = 'missing_identifier';

    public const MESSAGE_PREFERENCE_WITHOUT_PAYMENT = 'preference_without_payment';

    public const MESSAGE_APPROVED_PAYMENT_FOUND = 'approved_payment_found';

    public const MESSAGE_PAYMENT_STILL_OPEN = 'payment_still_open';

    public const MESSAGE_ALL_KNOWN_PAYMENTS_TERMINAL = 'all_known_payments_terminal';

    public const MESSAGE_PREFERENCE_LOOKUP_FAILED = 'preference_lookup_failed';

    public const MESSAGE_PAYMENT_LOOKUP_FAILED = 'payment_lookup_failed';

    public const MESSAGE_PREFERENCE_LOOKUP_INCOMPLETE = 'preference_lookup_incomplete';

    public const MESSAGE_PAYMENT_RESPONSE_INCOMPLETE = 'payment_response_incomplete';

    public const MESSAGE_PAYMENT_STATUS_UNKNOWN = 'payment_status_unknown';

    public const MESSAGE_PAYMENT_LINK_MISMATCH = 'payment_link_mismatch';

    public const MESSAGE_PAYMENT_CREDENTIALS_UNAVAILABLE = 'payment_credentials_unavailable';

    /**
     * Payment statuses that mean the buyer paid.
     */
    public const APPROVED_STATUSES = ['approved'];

    /**
     * Payment statuses still open on Mercado Pago.
     */
    public const OPEN_STATUSES = ['pending', 'in_process', 'authorized', 'in_mediation'];

    /**
     * Payment statuses that no longer hold the order.
     */
    public const TERMINAL_STATUSES = ['cancelled', 'rejected', 'refunded', 'charged_back'];

    /**
     * Message reported when payments disagree, from the most to the least relevant (approved is
     * reported as soon as it is found).
     */
    public const PRESERVE_PRIORITY = [
        self::MESSAGE_PAYMENT_STILL_OPEN,
        self::MESSAGE_PAYMENT_LINK_MISMATCH,
        self::MESSAGE_PAYMENT_LOOKUP_FAILED,
        self::MESSAGE_PAYMENT_RESPONSE_INCOMPLETE,
        self::MESSAGE_PAYMENT_STATUS_UNKNOWN,
    ];

    /**
     * Internal result of a payment in a terminal status.
     */
    private const PAYMENT_TERMINAL = 'terminal';

    /**
     * @var Config
     */
    protected $config;

    /**
     * @var PaymentLookup
     */
    protected $paymentLookup;

    /**
     * @param Config        $config
     * @param PaymentLookup $paymentLookup
     */
    public function __construct(
        Config $config,
        PaymentLookup $paymentLookup
    ) {
        $this->config = $config;
        $this->paymentLookup = $paymentLookup;
    }

    /**
     * Verify whether the order can be canceled.
     *
     * @param Order $order
     *
     * @return array with keys allowed (bool), value (allowed or preserved) and message
     */
    public function verify($order): array
    {
        $preferenceId = trim((string) $order->getExtOrderId());

        if ($preferenceId === '') {
            return $this->preserve(self::MESSAGE_MISSING_IDENTIFIER);
        }

        try {
            $headers = $this->getQueryHeaders($order);
        } catch (Exception $exc) {
            return $this->preserve(self::MESSAGE_PAYMENT_CREDENTIALS_UNAVAILABLE);
        }

        try {
            $search = $this->paymentLookup->searchMerchantOrders($preferenceId, $headers);
        } catch (UnexpectedValueException $exc) {
            // A body that is not a JSON object, or elements or payments that are not a JSON list (payments: {}).
            return $this->preserve(self::MESSAGE_PREFERENCE_LOOKUP_INCOMPLETE);
        } catch (Exception $exc) {
            return $this->preserve(self::MESSAGE_PREFERENCE_LOOKUP_FAILED);
        }

        $paymentIds = $this->getPaymentIds($search);

        if ($paymentIds === null) {
            return $this->preserve(self::MESSAGE_PREFERENCE_LOOKUP_INCOMPLETE);
        }

        if (!$this->belongsToTheOrder($search, $preferenceId, (string) $order->getIncrementId())) {
            return $this->preserve(self::MESSAGE_PAYMENT_LINK_MISMATCH);
        }

        if (empty($paymentIds)) {
            return $this->allow(self::MESSAGE_PREFERENCE_WITHOUT_PAYMENT);
        }

        $results = [];

        foreach ($paymentIds as $paymentId) {
            $result = $this->evaluatePayment($paymentId, (string) $order->getIncrementId(), $headers);

            if ($result === self::MESSAGE_APPROVED_PAYMENT_FOUND) {
                return $this->preserve($result);
            }

            $results[$result] = true;
        }

        foreach (self::PRESERVE_PRIORITY as $message) {
            if (isset($results[$message])) {
                return $this->preserve($message);
            }
        }

        return $this->allow(self::MESSAGE_ALL_KNOWN_PAYMENTS_TERMINAL);
    }

    /**
     * Headers of the Mercado Pago requests about the order, with the credential of the environment
     * (test or production) the preference was created in.
     *
     * @param Order $order
     *
     * @throws Exception when no credential matches that environment
     *
     * @return array
     */
    public function getQueryHeaders($order): array
    {
        return $this->config->getPaymentQueryClientHeaders(
            $order->getStoreId(),
            $this->getSavedEnvironment($order)
        );
    }

    /**
     * Environment (test or production) saved on the payment when the preference was created.
     *
     * @param Order $order
     *
     * @return bool|null null for orders created before it was saved
     */
    protected function getSavedEnvironment($order): ?bool
    {
        $payment = $order->getPayment();

        if (!$payment) {
            return null;
        }

        $isTest = $payment->getAdditionalInformation(Config::PAYMENT_IS_TEST);

        return $isTest === null ? null : (bool) $isTest;
    }

    /**
     * Payment ids of the merchant orders search, or null when the response is incomplete.
     *
     * The search is complete only when total is a non-negative integer equal to the number of merchant
     * orders returned; elements null with total 0 is a preference without merchant orders.
     *
     * @param array $search
     *
     * @return array|null
     */
    protected function getPaymentIds(array $search): ?array
    {
        $elements = $this->getCompleteElements($search);

        if ($elements === null) {
            return null;
        }

        $paymentIds = [];

        foreach ($elements as $merchantOrder) {
            if (!is_array($merchantOrder) || !isset($merchantOrder['payments']) || !is_array($merchantOrder['payments'])) {
                return null;
            }

            foreach ($merchantOrder['payments'] as $mpPayment) {
                $paymentId = is_array($mpPayment) && isset($mpPayment['id']) && is_scalar($mpPayment['id'])
                    ? (string) $mpPayment['id']
                    : '';

                if (!ctype_digit($paymentId)) {
                    return null;
                }

                $paymentIds[$paymentId] = $paymentId;
            }
        }

        return array_values($paymentIds);
    }

    /**
     * Merchant orders of the search, only when all of them came back.
     *
     * @param array $search
     *
     * @return array|null
     */
    protected function getCompleteElements(array $search): ?array
    {
        if (!array_key_exists('elements', $search) || !array_key_exists('total', $search)
            || is_bool($search['total'])
        ) {
            return null;
        }

        $total = filter_var($search['total'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if ($total === false) {
            return null;
        }

        if ($search['elements'] === null && $total === 0) {
            return [];
        }

        if (!is_array($search['elements']) || count($search['elements']) !== $total) {
            return null;
        }

        return $search['elements'];
    }

    /**
     * Whether every merchant order of the search is linked to the preference and to the order.
     *
     * @param array  $search      a complete search, see getPaymentIds()
     * @param string $preferenceId
     * @param string $incrementId
     *
     * @return bool
     */
    protected function belongsToTheOrder(array $search, string $preferenceId, string $incrementId): bool
    {
        foreach ((array) $search['elements'] as $merchantOrder) {
            if (!$this->isSameReference($merchantOrder, 'preference_id', $preferenceId)
                || !$this->isSameReference($merchantOrder, 'external_reference', $incrementId)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the field of a Mercado Pago response holds the expected value.
     *
     * @param array  $data
     * @param string $field
     * @param string $expected
     *
     * @return bool
     */
    protected function isSameReference(array $data, string $field, string $expected): bool
    {
        return isset($data[$field]) && is_scalar($data[$field]) && (string) $data[$field] === $expected;
    }

    /**
     * Read one payment and classify it.
     *
     * @param string $paymentId
     * @param string $incrementId
     * @param array  $headers
     *
     * @return string a MESSAGE_* constant, or PAYMENT_TERMINAL
     */
    protected function evaluatePayment(string $paymentId, string $incrementId, array $headers): string
    {
        try {
            $mpPayment = $this->paymentLookup->getPayment($paymentId, $headers);
        } catch (UnexpectedValueException $exc) {
            // A body that is not a JSON object.
            return self::MESSAGE_PAYMENT_RESPONSE_INCOMPLETE;
        } catch (Exception $exc) {
            return self::MESSAGE_PAYMENT_LOOKUP_FAILED;
        }

        if (!isset($mpPayment['id'], $mpPayment['status'])
            || !is_string($mpPayment['status'])
            || $mpPayment['status'] === ''
            || !array_key_exists('external_reference', $mpPayment)
        ) {
            return self::MESSAGE_PAYMENT_RESPONSE_INCOMPLETE;
        }

        // Attempts of the same order share the external reference: the payment read must be the one asked for.
        if (!$this->isSameReference($mpPayment, 'id', $paymentId)
            || !$this->isSameReference($mpPayment, 'external_reference', $incrementId)
        ) {
            return self::MESSAGE_PAYMENT_LINK_MISMATCH;
        }

        $status = $mpPayment['status'];

        if (in_array($status, self::APPROVED_STATUSES, true)) {
            return self::MESSAGE_APPROVED_PAYMENT_FOUND;
        }

        if (in_array($status, self::OPEN_STATUSES, true)) {
            return self::MESSAGE_PAYMENT_STILL_OPEN;
        }

        if (in_array($status, self::TERMINAL_STATUSES, true)) {
            return self::PAYMENT_TERMINAL;
        }

        return self::MESSAGE_PAYMENT_STATUS_UNKNOWN;
    }

    /**
     * Decision that allows the cancellation.
     *
     * @param string $message
     *
     * @return array
     */
    protected function allow(string $message): array
    {
        return ['allowed' => true, 'value' => self::VALUE_ALLOWED, 'message' => $message];
    }

    /**
     * Decision that preserves the order.
     *
     * @param string $message
     *
     * @return array
     */
    protected function preserve(string $message): array
    {
        return ['allowed' => false, 'value' => self::VALUE_PRESERVED, 'message' => $message];
    }
}
