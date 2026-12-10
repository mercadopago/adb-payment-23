<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Notification;

use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use MercadoPago\AdbPayment\Gateway\Response\FetchPaymentHandler;

/**
 * Whether the order already has the status and the payments of a Mercado Pago notification.
 *
 * The notification data (/v1/asgard/notification) is the same response the payment update hands to
 * FetchPaymentHandler, which saves the status and each payment in the additional information of the payment.
 * When they are equal, the payment update would change nothing but add "There is no update for the payment."
 * to the order history: the webhooks (Controller/MpIndex) and the status reconciliation (FetchStatus) skip it.
 */
class AppliedPaymentChecker
{
    /**
     * Order statuses in which an approved payment is still captured (FetchPaymentHandler::handle()).
     */
    public const APPROVABLE_ORDER_STATUSES = ['payment_review', 'pending'];

    /**
     * Mercado Pago statuses with their own checks: refunds, and the cancellation of the order.
     */
    public const STATUSES_WITH_OWN_CHECKS = ['refunded', 'cancelled', 'rejected'];

    /**
     * Whether the order already has the status and the payments of the notification.
     *
     * Refunds, cancelled and rejected payments keep their own checks, an order in payment review is updated again,
     * and so is an approved payment that is still to be captured. Anything missing or different is not applied.
     *
     * @param mixed $mpStatus
     * @param mixed $order
     * @param array $mercadopagoData
     *
     * @return bool
     */
    public function isApplied($mpStatus, $order, array $mercadopagoData): bool
    {
        if (!is_string($mpStatus)
            || !$order instanceof OrderInterface
            || in_array($mpStatus, self::STATUSES_WITH_OWN_CHECKS, true)
            || $order->getState() === Order::STATE_PAYMENT_REVIEW
        ) {
            return false;
        }

        if ($mpStatus === FetchPaymentHandler::RESPONSE_STATUS_APPROVED
            && in_array($order->getStatus(), self::APPROVABLE_ORDER_STATUSES, true)
        ) {
            return false;
        }

        $payment = $order->getPayment();
        $paymentsDetails = $mercadopagoData[FetchPaymentHandler::PAYMENT_DETAILS] ?? null;

        if (!$payment
            || ($mercadopagoData[FetchPaymentHandler::STATUS] ?? null) !== $mpStatus
            || (string) $payment->getAdditionalInformation(FetchPaymentHandler::MP_STATUS) !== $mpStatus
            || !is_array($paymentsDetails)
            || $paymentsDetails === []
        ) {
            return false;
        }

        $paymentIndexList = $payment->getAdditionalInformation('payment_index_list');

        if (!is_array($paymentIndexList) || count($paymentIndexList) !== count($paymentsDetails)) {
            return false;
        }

        foreach (array_values($paymentsDetails) as $index => $paymentDetail) {
            if (!is_array($paymentDetail) || !$this->isPaymentApplied($payment, $index, $paymentDetail)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a payment of the notification is the one saved at the given index (FetchPaymentHandler).
     *
     * @param \Magento\Payment\Model\InfoInterface $payment
     * @param int                                  $index
     * @param array                                $paymentDetail
     *
     * @return bool
     */
    private function isPaymentApplied($payment, $index, array $paymentDetail): bool
    {
        $paymentId = $paymentDetail[FetchPaymentHandler::ID] ?? null;

        if ($paymentId === null || (string) $paymentId === '') {
            return false;
        }

        $methodInfo = $paymentDetail[FetchPaymentHandler::PAYMENT_METHOD_INFO] ?? null;
        $methodInfo = is_array($methodInfo) ? $methodInfo : [];

        // Every field that FetchPaymentHandler::updatePaymentByIndex() saves for the payment, with the value the
        // notification brings: if one of them changed, the update must run.
        $fields = [
            [FetchPaymentHandler::PAYMENT_ID, $paymentDetail[FetchPaymentHandler::ID] ?? null],
            [FetchPaymentHandler::PAYMENT_TYPE, $paymentDetail[FetchPaymentHandler::PAYMENT_METHOD_ID] ?? null],
            [FetchPaymentHandler::PAYMENT_STATUS, $paymentDetail[FetchPaymentHandler::STATUS] ?? null],
            [FetchPaymentHandler::PAYMENT_STATUS_DETAIL, $paymentDetail[FetchPaymentHandler::STATUS_DETAIL] ?? null],
            [FetchPaymentHandler::PAYMENT_TOTAL_AMOUNT, $paymentDetail[FetchPaymentHandler::TOTAL_AMOUNT] ?? null],
            [FetchPaymentHandler::PAYMENT_PAID_AMOUNT, $paymentDetail[FetchPaymentHandler::PAID_AMOUNT] ?? null],
            [FetchPaymentHandler::PAYMENT_CARD_NUMBER, $methodInfo[FetchPaymentHandler::LAST_FOUR_DIGITS] ?? null],
            [FetchPaymentHandler::PAYMENT_INSTALLMENTS, $methodInfo[FetchPaymentHandler::INSTALLMENTS] ?? null],
        ];

        // The handler saves the expiration only when the notification has it.
        if (isset($methodInfo[FetchPaymentHandler::DATE_OF_EXPIRATION])) {
            $fields[] = [
                FetchPaymentHandler::PAYMENT_EXPIRATION,
                $methodInfo[FetchPaymentHandler::DATE_OF_EXPIRATION],
            ];
        }

        foreach ($fields as [$savedKey, $notified]) {
            $saved = $payment->getAdditionalInformation(str_replace('%', $index, $savedKey));

            if (!$this->isSameValue($saved, $notified)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Compare a saved value with a notified one: amounts as numbers (115 and 115.0), the rest as text.
     *
     * @param mixed $saved
     * @param mixed $notified
     *
     * @return bool
     */
    private function isSameValue($saved, $notified): bool
    {
        if (is_numeric($saved) && is_numeric($notified)) {
            return abs((float) $saved - (float) $notified) < 0.00001;
        }

        if (is_array($saved) || is_object($saved) || is_array($notified) || is_object($notified)) {
            return false;
        }

        return (string) $saved === (string) $notified;
    }
}
