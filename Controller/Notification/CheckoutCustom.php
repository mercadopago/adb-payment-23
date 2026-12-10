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
use MercadoPago\AdbPayment\Controller\MpIndex;
use Throwable;

/**
 * Controler Notification Checkout Custom - Notification of receivers for Checkout Custom Methods.
 */
class CheckoutCustom extends MpIndex implements CsrfAwareActionInterface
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
        $mpTransactionId = $mercadopagoData['transaction_id'];
        $mpStatus = $mercadopagoData['status'];
        $notificationId = $mercadopagoData['notification_id'];
        $paymentsDetails = $mercadopagoData['payments_details'];

        if ($mpStatus === 'refunded' && !empty($mercadopagoData["multiple_payment_transaction_id"])) {
            $mpTransactionId = $mercadopagoData["multiple_payment_transaction_id"];
        }

        return $this->initProcess($mpTransactionId, $mpStatus, $notificationId, $paymentsDetails, $mercadopagoData);
    }

    /**
     * Init Process.
     *
     * @param string $mpTransactionId
     * @param string $mpStatus
     * @param string $notificationId
     * @param $respData
     *
     * @return ResultInterface
     */
    public function initProcess(
        $mpTransactionId,
        $mpStatus,
        $notificationId,
        $paymentsDetails,
        $respData = null
    ) {
        $searchCriteria = $this->searchCriteria->addFilter('txn_id', $mpTransactionId)
            ->create();

        try {
            /** @var TransactionRepositoryInterface $transactions */
            $transactions = $this->transaction->getList($searchCriteria)->getItems();
        } catch (Exception $exc) {
            return $this->createNotificationErrorResult($exc);
        }

        $origin = '';
        $results = [];
        $mpAmountRefund = null;
        $process = [];
        $resultData = [];
        $refundId = null;

        foreach ($transactions as $transaction) {
            if ($mpStatus == 'approved' && $transaction->getTxnType() == 'capture') {
                // The capture of an approved card payment has nothing to update, but a closed order answers
                // the same 412 as the other methods, before any write.
                $closedOrderResult = $this->getClosedOrderResult($this->getOrderData($transaction->getOrderId()));

                if ($closedOrderResult) {
                    return $this->createResult($closedOrderResult['code'], [$closedOrderResult['msg']]);
                }

                continue;
            }

            $order = $this->getOrderData($transaction->getOrderId());

            if ($mpStatus === 'refunded') {
                foreach ($paymentsDetails as $paymentsDetail) {
                    $refunds = $paymentsDetail['refunds'];

                    foreach ($respData['refunds_notifying'] as $refundNotifying) {
                        if (
                            isset($refunds[$refundNotifying['id']])
                            && $refundNotifying['notifying']
                        ) {
                            if (isset($refunds[$refundNotifying['id']]['metadata']['origem'])) {
                                $origin = $refunds[$refundNotifying['id']]['metadata']['origem'];
                            }
                            $mpAmountRefund = $refundNotifying['amount'];
                            $refundId = $refundNotifying['id'];

                            $process = $this->processNotification($mpStatus, $order, $notificationId, $refundId, $mpAmountRefund, $origin);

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
                    $mpStatus,
                    $order,
                    $notificationId,
                    $refundId,
                    $mpAmountRefund,
                    $origin,
                    $respData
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
     * Process Notification.
     *
     * @param string          $mpStatus
     * @param OrderRepository $order
     * @param string|null     $mpAmountRefund
     * @param string $notificationId
     * @param string|null     $origin
     * @param array|null      $mercadopagoData Notification data: a resend that changes nothing is not applied again.
     *
     * @return array
     */
    public function processNotification(
        $mpStatus,
        $order,
        $notificationId,
        $refundId,
        $mpAmountRefund = null,
        $origin = null,
        $mercadopagoData = null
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
            // msg can be an array (412 for a closed order): never compare it with strcmp(). Anything else than
            // a refund (a closed order, a canceled order, a resend already applied) is answered as is.
            if (
                !$this->isNotificationMessage($isNotApplicable['msg'], 'Refund notification for order refunded directly in Mercado Pago.')
                && !$this->isNotificationMessage($isNotApplicable['msg'], self::REFUND_PENDING_UPDATE)
                && !$this->isNotificationMessage($isNotApplicable['msg'], 'Refund notification for order already closed.')
                && !$this->isNotificationMessage($isNotApplicable['msg'], 'Notification response for online refund created in magento')
            ) {
                return $isNotApplicable;
            }
        }
        // A failed payment update is thrown (500 in answerNotification()), not acknowledged with 200.
        $updatedOrder = $this->fetchStatus->fetchFromNotification($order->getEntityId(), $notificationId);

        // The credit memo of a refund is followed by this update: record that it finished, so a resend after
        // a failure here resumes it, and a resend after it writes nothing.
        if ($isNotApplicable['isInvalid']) {
            $this->markRefundPaymentUpdated($isNotApplicable['msg'], $order, $refundId);
        }

        $order = $updatedOrder;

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
