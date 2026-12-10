<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Gateway\Response;

use InvalidArgumentException;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Gateway\Response\HandlerInterface;
use Magento\Sales\Model\Order\Payment\Transaction;

/**
 * Gateway response to Transaction Details by Bank Transfer.
 */
class TxnIdBankTransferHandler implements HandlerInterface
{
    /**
     * Payment Id response value.
     */
    public const PAYMENT_ID = 'id';

    /**
     * Payment Id block name.
     */
    public const MP_PAYMENT_ID = 'mp_payment_id';

    /**
     * Status response value.
     */
    public const STATUS = 'status';

    /**
     * MP Status block name.
     */
    public const MP_STATUS = 'mp_status';

    /**
     * Status response value.
     */
    public const STATUS_DETAIL = 'status_detail';

    /**
     * MP Status Detail block name.
     */
    public const MP_STATUS_DETAIL = 'mp_status_detail';

    /**
     * Date of Expiration block name.
     */
    public const DATE_OF_EXPIRATION = 'date_of_expiration';

    /**
     * Barcode block name.
     */
    public const BARCODE = 'barcode';

    /**
     * Line Code block name.
     */
    public const LINE_CODE = 'line_code';

    /**
     * Barcode Content block name.
     */
    public const CONTENT = 'content';

    /**
     * Transaction Details block name.
     */
    public const TRANSACTION_DETAILS = 'transaction_details';

    /**
     * Verification Code block name.
     */
    public const VERIFICATION_CODE = 'verification_code';

    /**
     * External Resource Url block name.
     */
    public const EXTERNAL_RESOURCE_URL = 'external_resource_url';

    /**
     * Financial Institution block name.
     */
    public const FINANCIAL_INSTITUTION = 'financial_institution';

    /**
     * Handles.
     *
     * @param array $handlingSubject
     * @param array $response
     *
     * @return void
     */
    public function handle(array $handlingSubject, array $response)
    {
        if (!isset($handlingSubject['payment'])
            || !$handlingSubject['payment'] instanceof PaymentDataObjectInterface
        ) {
            throw new InvalidArgumentException('Payment data object should be provided');
        }

        $paymentDO = $handlingSubject['payment'];

        $payment = $paymentDO->getPayment();

        $this->setAddtionalInformation($payment, $response);

        $transactionId = $response[self::PAYMENT_ID];
        $payment->setTransactionId($transactionId);
        $payment->setIsTransactionPending(1);
        $payment->setIsTransactionClosed(false);
        $payment->setAuthorizationTransaction($transactionId);
        $payment->addTransaction(Transaction::TYPE_AUTH);

        $order = $payment->getOrder();
        $order->setState(\Magento\Sales\Model\Order::STATE_NEW);
        $order->setStatus('pending');
        $comment = __('Awaiting payment.');
        $order->addStatusHistoryComment($comment, $payment->getOrder()->getStatus());
    }

    /**
     * Set Additional Information.
     *
     * Optional response fields are saved only when Mercado Pago returns them.
     * The financial institution chosen in the checkout (PSE and Webpay) is
     * kept when the response does not have it.
     *
     * @param InfoInterface $payment
     * @param array         $response
     *
     * @return void
     */
    public function setAddtionalInformation($payment, $response)
    {
        $payment->setAdditionalInformation(
            self::MP_PAYMENT_ID,
            $response[self::PAYMENT_ID]
        );

        $this->setIfPresent($payment, self::MP_STATUS, $response[self::STATUS] ?? null);
        $this->setIfPresent($payment, self::MP_STATUS_DETAIL, $response[self::STATUS_DETAIL] ?? null);
        $this->setIfPresent($payment, self::BARCODE, $response[self::BARCODE][self::CONTENT] ?? null);
        $this->setIfPresent($payment, self::DATE_OF_EXPIRATION, $response[self::DATE_OF_EXPIRATION] ?? null);

        $transactionDetails = $response[self::TRANSACTION_DETAILS] ?? [];
        $transactionDetails = is_array($transactionDetails) ? $transactionDetails : [];

        $this->setIfPresent(
            $payment,
            self::FINANCIAL_INSTITUTION,
            $transactionDetails[self::FINANCIAL_INSTITUTION] ?? null
        );
        $this->setIfPresent(
            $payment,
            self::EXTERNAL_RESOURCE_URL,
            $transactionDetails[self::EXTERNAL_RESOURCE_URL] ?? null
        );
    }

    /**
     * Set an additional information only when the response has the value.
     *
     * @param InfoInterface $payment
     * @param string        $key
     * @param mixed         $value
     *
     * @return void
     */
    private function setIfPresent($payment, string $key, $value)
    {
        if ($value !== null) {
            $payment->setAdditionalInformation($key, $value);
        }
    }
}
