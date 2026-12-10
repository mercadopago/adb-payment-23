<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Controller\Notification;

use Exception;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Sales\Model\Order\Payment\Transaction;
use MercadoPago\AdbPayment\Controller\MpIndex;
use Throwable;

/**
 * Controler Notification Checkout Pro - Notification of receivers for Checkout Pro Methods.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class CheckoutPro extends MpIndex implements CsrfAwareActionInterface
{
    /**
     * Create Csrf Validation Exception.
     *
     * @param RequestInterface $request
     *
     * @return null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        if ($request) {
            return null;
        }
    }

    /**
     * Validate For Csrf.
     *
     * @param RequestInterface $request
     *
     * @return bool true
     */
    public function validateForCsrf(RequestInterface $request): bool
    {
        if ($request) {
            return true;
        }
    }

    /**
     * Execute.
     *
     * @return ResultInterface
     */
    public function execute()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->createResult(
                404,
                [
                    'error'   => 404,
                    'message' => __('You should not be here...'),
                ]
            );
        }

        return $this->answerNotification();
    }

    /**
     * Process the notification data loaded from the Mercado Pago API.
     *
     * Called by MpIndex::answerNotification() after the payload validation: any failure here is
     * answered with a generic 500, never with 200 or 4xx.
     *
     * @param array $mercadopagoData
     *
     * @throws Throwable
     *
     * @return ResultInterface
     */
    protected function handleNotification(array $mercadopagoData)
    {
        $mpAmountRefund = null;

        $mpTransactionId = $mercadopagoData['preference_id'];
        $mpStatus = $mercadopagoData['status'];
        $childTransactionId = $mercadopagoData['payments_details'][0]['id'];
        $paymentsDetails = $mercadopagoData['payments_details'];

        if ($mpStatus !== 'approved'
            && $mpStatus !== 'refunded'
            && $mpStatus !== 'pending'
            && $mpStatus !== 'cancelled'
            && $mpStatus !== 'complete'
        ) {
            /** @var ResultInterface $result */
            $result = $this->createResult(200, ['empty' => null]);
            return $result;
        }

        if ($mpStatus === 'refunded' && !empty($mercadopagoData["multiple_payment_transaction_id"])) {
            $mpTransactionId = $mercadopagoData["multiple_payment_transaction_id"];
        }

        $searchCriteria = $this->searchCriteria
            ->addFilter('txn_id', $mpTransactionId)
            ->addFilter('txn_type', 'order')
            ->create();

        try {
            /** @var TransactionRepositoryInterface $transactions */
            $transactions = $this->transaction->getList($searchCriteria)->getItems();
        } catch (Exception $exc) {
            return $this->createNotificationErrorResult($exc);
        }

        $origin = '';
        $resultData = [];
        $refundId = null;

        foreach ($transactions as $transaction) {
            $order = $this->getOrderData($transaction->getOrderId());
            $payment = $order->getPayment();
            $transactionId = $payment->getLastTransId();

            if ($mpStatus === 'refunded') {
                foreach ($paymentsDetails as $paymentsDetail) {
                    $refunds = $paymentsDetail['refunds'];

                    foreach ($mercadopagoData['refunds_notifying'] as $refundNotifying) {
                        if (
                            isset($refunds[$refundNotifying['id']])
                            && $refundNotifying['notifying']
                        ) {
                            if (isset($refunds[$refundNotifying['id']]['metadata']['origem'])) {
                                $origin = $refunds[$refundNotifying['id']]['metadata']['origem'];
                            }
                            $mpAmountRefund = $refundNotifying['amount'];
                            $refundId = $refundNotifying['id'];

                            $process = $this->processNotification(
                                $mpTransactionId,
                                $mpStatus,
                                $childTransactionId,
                                $order,
                                $refundId,
                                $mpAmountRefund,
                                $mercadopagoData,
                                $origin
                            );

                            array_push($resultData, $process['msg']);

                            if ($process['code'] !== 200) {
                                /** @var ResultInterface $result */
                                return $this->createResult(
                                    $process['code'],
                                    $resultData
                                );
                            }
                        }
                    }
                }
            } else {
                $process = $this->processNotification(
                    $mpTransactionId,
                    $mpStatus,
                    $childTransactionId,
                    $order,
                    $refundId,
                    $mpAmountRefund,
                    $mercadopagoData,
                    $origin
                );

                array_push($resultData, $process['msg']);

                if ($process['code'] !== 200) {
                    /** @var ResultInterface $result */
                    return $this->createResult(
                        $process['code'],
                        $resultData
                    );
                }

                // A resend already applied does not add the child payments again.
                if ($mpStatus === 'pending'
                    && !$this->isNotificationMessage($process['msg'], self::NOTIFICATION_ALREADY_APPLIED)
                ) {
                    $this->updateDetails($mercadopagoData, $order);
                }
            }

            if (sizeof($resultData) === 0) {
                /** @var ResultInterface $result */
                $result = $this->createResult(
                    422,
                    'Nothing to proccess'
                );
                return $result;
            }
        }

        /** @var ResultInterface $result */
        $result = $this->createResult(200, ['empty' => null]);

        return $result;
    }

    /**
     * Update Details.
     *
     * @param array           $mercadopagoData
     * @param OrderRepository $order
     */
    public function updateDetails(
        $mercadopagoData,
        $order
    ) {
        $orderId = $order->getId();
        $childTransctions = $mercadopagoData['payments_details'];

        foreach ($childTransctions as $child) {
            $this->checkoutProAddChildInformation($orderId, $child['id']);
        }
    }

    /**
     * Whether the order already has the status and the payments of the notification, and each payment its
     * child authorization transaction (otherwise the notification is processed to add it).
     *
     * @param string          $mpStatus
     * @param OrderRepository $order
     * @param array           $mercadopagoData
     *
     * @return bool
     */
    protected function isNotificationAlreadyApplied($mpStatus, $order, array $mercadopagoData)
    {
        if (!parent::isNotificationAlreadyApplied($mpStatus, $order, $mercadopagoData)) {
            return false;
        }

        foreach ($mercadopagoData['payments_details'] as $paymentDetail) {
            $searchCriteria = $this->searchCriteria
                ->addFilter('txn_id', (string) $paymentDetail['id'])
                ->addFilter('order_id', $order->getEntityId())
                ->addFilter('txn_type', Transaction::TYPE_AUTH)
                ->create();

            if (!$this->transaction->getList($searchCriteria)->getItems()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Create Child.
     *
     * @param string          $mpTransactionId
     * @param string          $childTransactionId
     * @param OrderRepository $order
     *
     * @return void
     */
    public function createChild(
        $mpTransactionId,
        $childTransactionId,
        $order
    ) {
        $payment = $order->getPayment();
        $payment->setShouldCloseParentTransaction(true);
        $payment->setParentTransactionId($mpTransactionId);
        $payment->setTransactionId($childTransactionId);
        $payment->setIsTransactionPending(1);
        $payment->setIsTransactionClosed(false);
        $payment->setAuthorizationTransaction($childTransactionId);
        $payment->addTransaction(Transaction::TYPE_AUTH);
        $order->save();
    }

    /**
     * Process Notification.
     *
     * @param string          $mpTransactionId
     * @param string          $mpStatus
     * @param string          $childTransactionId
     * @param OrderRepository $order
     * @param string|null     $mpAmountRefund
     *
     * @return array
     */
    public function processNotification(
        $mpTransactionId,
        $mpStatus,
        $childTransactionId,
        $order,
        $refundId,
        $mpAmountRefund = null,
        $mercadopagoData = null,
        $origin = null
    ) {
        $result = [];

        $isNotApplicable = $this->filterInvalidNotification(
            $mpStatus,
            $order,
            $refundId,
            $mpAmountRefund,
            $origin,
            $mercadopagoData
        );

        if ($isNotApplicable['isInvalid']) {
            // Closed order (412): answer as is, before the chain below that adds the child payments,
            // so a closed order never gets a new authorization transaction.
            if ((int) $isNotApplicable['code'] === 412) {
                return $isNotApplicable;
            }

            // Already applied in Magento (a refund with its credit memo, a cancelled notification for a
            // canceled order, or a resend with the status and the payments the order has): answered as is,
            // without the chain below, which would add (and reopen) the child payments, change the
            // last_trans_id and update and save the order again.
            if ($this->isNotificationMessage($isNotApplicable['msg'], self::REFUND_ALREADY_PROCESSED)
                || $this->isNotificationMessage($isNotApplicable['msg'], self::ORDER_ALREADY_CANCELED)
                || $this->isNotificationMessage($isNotApplicable['msg'], self::NOTIFICATION_ALREADY_APPLIED)
            ) {
                return $isNotApplicable;
            }

            if (!$this->isNotificationMessage($isNotApplicable['msg'], 'Refund notification for order refunded directly in Mercado Pago.')) {
                $this->updateDetails($mercadopagoData, $order);
                $this->markRefundPaymentUpdated($isNotApplicable['msg'], $order, $refundId);

                $result = [
                    'isInvalid' => true,
                    'code'      => 200,
                    'msg'       => [
                        'error'   => 200,
                        'message' => __('Order not yet closed in Magento.'),
                        'state'   => $order->getState(),
                        'tatus'   => $order->getStatus(),
                    ],
                ];

                return $result;
            } else if (!$this->isNotificationMessage($isNotApplicable['msg'], 'Refund notification for order already closed.')) {
                $this->updateDetails($mercadopagoData, $order);
                $this->markRefundPaymentUpdated($isNotApplicable['msg'], $order, $refundId);

                $result = [
                    'isInvalid' => true,
                    'code'      => 200,
                    'msg'       => [
                        'error'   => 200,
                        'message' => __('Order already closed in Magento.'),
                        'state'   => $order->getState(),
                        'tatus'   => $order->getStatus(),
                    ],
                ];

                return $result;
            } else if (!$this->isNotificationMessage($isNotApplicable['msg'], 'Notification response for online refund created in magento')) {
                $this->updateDetails($mercadopagoData, $order);
                $this->markRefundPaymentUpdated($isNotApplicable['msg'], $order, $refundId);

                $result = [
                    'isInvalid' => true,
                    'code'      => 200,
                    'msg'       => [
                        'error'   => 200,
                        'message' => __('Notification response for online refund.'),
                        'state'   => $order->getState(),
                        'tatus'   => $order->getStatus(),
                    ],
                ];

                return $result;
            } else {
                return $isNotApplicable;
            }
        }

        $this->createChild($mpTransactionId, $childTransactionId, $order);

        $notificationId = $mercadopagoData['notification_id'];

        // A failed payment update is thrown (500 in answerNotification()), not acknowledged with 200.
        $order = $this->fetchStatus->fetchFromNotification($order->getEntityId(), $notificationId);

        $result = [
            'code'  => 200,
            'msg'   => [
                'order'     => $order->getIncrementId(),
                'state'     => $order->getState(),
                'status'    => $order->getStatus(),
            ],
        ];

        return $result;
    }
}
