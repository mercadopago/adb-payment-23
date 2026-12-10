<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Controller;

use Exception;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Notification\NotifierInterface as NotifierPool;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\View\Result\PageFactory;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\OrderRepository;
use Magento\Sales\Model\Service\CreditmemoService;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Model\Console\Command\Notification\CheckoutProAddChildPayment;
use MercadoPago\AdbPayment\Model\Console\Command\Notification\FetchStatus;
use Magento\Sales\Model\Order\Payment\Transaction;
use MercadoPago\AdbPayment\Model\MPApi\Notification;
use MercadoPago\AdbPayment\Model\Notification\AppliedPaymentChecker;
use MercadoPago\AdbPayment\Model\Notification\InvalidNotificationException;
use Throwable;

/**
 * Class Mercado Pago Index.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
abstract class MpIndex extends Action
{
    /**
     * HTTP status for a notification whose payload cannot be processed (missing or invalid notification_id).
     */
    public const HTTP_BAD_REQUEST = 400;

    /**
     * HTTP status for an unexpected failure while processing a notification.
     */
    public const HTTP_INTERNAL_ERROR = 500;

    /**
     * Message of a refund notification whose refund already has its credit memo in Magento.
     */
    public const REFUND_ALREADY_PROCESSED = 'Refund notification already processed.';

    /**
     * Mercado Pago statuses that cancel the order in Magento (FetchPaymentHandler: registerVoidNotification()).
     */
    public const TERMINAL_NEGATIVE_STATUSES = ['cancelled', 'rejected'];

    /**
     * Message of a cancelled or rejected notification for an order already canceled in Magento.
     */
    public const ORDER_ALREADY_CANCELED = 'Notification for order already canceled.';

    /**
     * Message of a refund notification whose credit memo is in Magento but whose payment update did not finish.
     */
    public const REFUND_PENDING_UPDATE = 'Refund notification with the payment update pending.';

    /**
     * Additional information of the refund transaction: the payment update after the credit memo finished.
     */
    public const REFUND_PAYMENT_UPDATED = 'mp_payment_updated';

    /**
     * Message of a notification resent with the status and the payments the order already has.
     */
    public const NOTIFICATION_ALREADY_APPLIED = 'Notification already applied to the order.';

    /**
     * HTTP status of a notification for an order already closed in Magento.
     */
    public const HTTP_PRECONDITION_FAILED = 412;

    /**
     * @var Config
     */
    protected $config;

    /**
     * @var SearchCriteriaBuilder
     */
    protected $searchCriteria;

    /**
     * @var TransactionRepositoryInterface
     */
    protected $transaction;

    /**
     * @var Json
     */
    protected $json;

    /**
     * @var OrderRepository
     */
    protected $orderRepository;

    /**
     * @var PageFactory
     */
    protected $pageFactory;

    /**
     * @var JsonFactory
     */
    protected $resultJsonFactory;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var FetchStatus
     */
    protected $fetchStatus;

    /**
     * @var NotifierPool
     */
    protected $notifierPool;

    /**
     * @var CreditmemoFactory
     */
    protected $creditMemoFactory;

    /**
     * @var CreditmemoService
     */
    protected $creditMemoService;

    /**
     * @var Invoice
     */
    protected $invoice;

    /**
     * @var CheckoutProAddChildPayment
     */
    protected $addChildPayment;

    /**
     * @var Notification
     */
    protected $mpApiNotification;

    /**
     * @var AppliedPaymentChecker
     */
    protected $appliedPaymentChecker;

    /**
     * @param Config                         $config
     * @param Context                        $context
     * @param Json                           $json
     * @param SearchCriteriaBuilder          $searchCriteria
     * @param TransactionRepositoryInterface $transaction
     * @param OrderRepository                $orderRepository
     * @param PageFactory                    $pageFactory
     * @param JsonFactory                    $resultJsonFactory
     * @param Logger                         $logger
     * @param FetchStatus                    $fetchStatus
     * @param NotifierPool                   $notifierPool
     * @param CreditmemoFactory              $creditMemoFactory
     * @param CreditmemoService              $creditMemoService
     * @param Invoice                        $invoice
     * @param CheckoutProAddChildPayment     $addChildPayment
     * @param Notification                   $mpApiNotification
     * @param AppliedPaymentChecker          $appliedPaymentChecker
     *
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        Config $config,
        Context $context,
        Json $json,
        SearchCriteriaBuilder $searchCriteria,
        TransactionRepositoryInterface $transaction,
        OrderRepository $orderRepository,
        PageFactory $pageFactory,
        JsonFactory $resultJsonFactory,
        Logger $logger,
        FetchStatus $fetchStatus,
        NotifierPool $notifierPool,
        CreditmemoFactory $creditMemoFactory,
        CreditmemoService $creditMemoService,
        Invoice $invoice,
        CheckoutProAddChildPayment $addChildPayment,
        Notification $mpApiNotification,
        AppliedPaymentChecker $appliedPaymentChecker
    ) {
        parent::__construct($context);
        $this->config = $config;
        $this->json = $json;
        $this->searchCriteria = $searchCriteria;
        $this->transaction = $transaction;
        $this->orderRepository = $orderRepository;
        $this->pageFactory = $pageFactory;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->logger = $logger;
        $this->fetchStatus = $fetchStatus;
        $this->notifierPool = $notifierPool;
        $this->creditMemoFactory = $creditMemoFactory;
        $this->creditMemoService = $creditMemoService;
        $this->invoice = $invoice;
        $this->addChildPayment = $addChildPayment;
        $this->mpApiNotification = $mpApiNotification;
        $this->appliedPaymentChecker = $appliedPaymentChecker;
    }

    /**
     * Get Order Data.
     *
     * @param string $orderId
     *
     * @return OrderRepository|ResultInterface
     */
    public function getOrderData($orderId)
    {
        try {
            /** @var OrderRepository $order */
            $order = $this->orderRepository->get($orderId);
        } catch (Exception $exc) {
            return $this->createResult(
                500,
                [
                    'error'   => 500,
                    'message' => $exc->getMessage(),
                ]
            );
        }

        return $order;
    }

    /**
     * Create Result.
     *
     * @param int   $statusCode
     * @param array $data
     *
     * @return ResultInterface
     */
    public function createResult($statusCode, $data)
    {
        /** @var JsonFactory $resultPage */
        $resultPage = $this->resultJsonFactory->create();
        $resultPage->setHttpResponseCode($statusCode);
        $resultPage->setData($data);

        return $resultPage;
    }

    /**
     * Filter Invalid Notification.
     *
     * @param string          $mpStatus
     * @param OrderRepository $order
     * @param string|null     $mpAmountRefound
     * @param string|null     $origin
     * @param array|null      $mercadopagoData Notification data, to tell a resend that changes nothing.
     *
     * @return array
     */
    public function filterInvalidNotification(
        $mpStatus,
        $order,
        $refundId,
        $mpAmountRefound = null,
        $origin = null,
        $mercadopagoData = null
    ) {
        $result = [];

        if (!$order->getEntityId()) {
            $result = [
                'isInvalid' => true,
                'code'      => 406,
                'msg'       => __('Order not found.'),
            ];

            return $result;
        }

        if ($mpStatus === 'refunded') {
            if (isset($origin) && $origin === 'magento') {
                $result = [
                    'isInvalid' => true,
                    'code'      => 200,
                    'msg'       => 'Notification response for online refund created in magento',
                ];
                return $result;
            }

            // The same refund notified again (a resend after a failure, or a duplicate): its credit memo is
            // already in Magento. When the payment update that follows it was done too, nothing is written,
            // not even an admin notification; otherwise only that update is resumed.
            if ($this->hasRefundCreditMemo($order, $refundId)) {
                return $this->getProcessedRefundResult($order, $refundId);
            }

            if ($order->getState() !== \Magento\Sales\Model\Order::STATE_CLOSED) {
                $storeId = $order->getStoreId();
                $applyRefund = $this->config->isApplyRefund($storeId);

                if ($applyRefund) {
                    $result = $this->refund($order, $refundId, $mpAmountRefound);

                    // A refund found already done inside the lock has no description: nothing to notify.
                    if (!is_array($result) || !isset($result['description'])) {
                        return $result;
                    }

                    $header = __('Mercado Pago, refund notification');

                    $description = $result['description'];

                    $this->notifierPool->addCritical($header, $description);

                    return $result;
                }

                $result = [
                    'isInvalid' => true,
                    'code'      => 200,
                    'msg'       => __('Unable to apply refund.'),
                ];

                return $result;
            }

            if ($order->getState() === \Magento\Sales\Model\Order::STATE_CLOSED) {{
                $header = __('Mercado Pago, refund notification');

                $description = __(
                    'Invalid notification. The order %1 has already been closed.',
                    $order->getIncrementId()
                );

                $this->notifierPool->addCritical($header, $description);

                $result = [
                'isInvalid' => true,
                'code'      => 200,
                'msg'       => 'Refund notification for order already closed.',
                ];

                return $result;
            }}

            $result = [
                'isInvalid' => true,
                'code'      => 412,
                'msg'       => __('Unavailable.'),
            ];

            return $result;
        }

        $closedOrderResult = $this->getClosedOrderResult($order);

        if ($closedOrderResult) {
            return $closedOrderResult;
        }

        // A cancelled or rejected payment for an order already canceled (by the cancellation cron, the admin
        // or an earlier notification) is already applied: the payment update would only fail in
        // Order::registerCancellation() ("We cannot cancel this order.") and answer 500 on every resend.
        if (in_array($mpStatus, self::TERMINAL_NEGATIVE_STATUSES, true)
            && $order->getState() === \Magento\Sales\Model\Order::STATE_CANCELED
        ) {
            return [
                'isInvalid' => true,
                'code'      => 200,
                'msg'       => self::ORDER_ALREADY_CANCELED,
            ];
        }

        // A resend of a notification already applied (same status and same payments): the payment update
        // would change nothing but add "There is no update for the payment." to the order history.
        if (is_array($mercadopagoData) && $this->isNotificationAlreadyApplied($mpStatus, $order, $mercadopagoData)) {
            return [
                'isInvalid' => true,
                'code'      => 200,
                'msg'       => self::NOTIFICATION_ALREADY_APPLIED,
            ];
        }

        $result = [
            'isInvalid' => false,
        ];

        return $result;
    }

    /**
     * The 412 result of a notification for an order already closed in Magento, answered before any write.
     *
     * @param mixed $order
     *
     * @return array|null Null when the order is not closed.
     */
    protected function getClosedOrderResult($order)
    {
        if (!$order instanceof OrderInterface || $order->getState() !== Order::STATE_CLOSED) {
            return null;
        }

        return [
            'isInvalid' => true,
            'code'      => self::HTTP_PRECONDITION_FAILED,
            'msg'       => [
                'error'   => self::HTTP_PRECONDITION_FAILED,
                'message' => __('Unavailable.'),
                'state'   => $order->getState(),
            ],
        ];
    }

    /**
     * Whether the order already has the status and the payments of the notification (AppliedPaymentChecker).
     *
     * @param string         $mpStatus
     * @param OrderInterface $order
     * @param array          $mercadopagoData
     *
     * @return bool
     */
    protected function isNotificationAlreadyApplied($mpStatus, $order, array $mercadopagoData)
    {
        return $this->appliedPaymentChecker->isApplied($mpStatus, $order, $mercadopagoData);
    }

    /**
     * Checkout Pro Add Child Information.
     *
     * @param int    $orderId
     * @param string $childId
     *
     * @return void
     */
    public function checkoutProAddChildInformation(
        $orderId,
        $childId
    ) {
        // A failed payment update is thrown (500 in answerNotification()), not acknowledged with 200.
        $this->addChildPayment->addFromNotification($orderId, $childId);
    }

    /**
     * Refund Transction.
     *
     * Refunds offline in Magento a refund made directly in Mercado Pago, keyed by the Mercado Pago refund id,
     * so a resend of the same notification never refunds twice.
     *
     * The check and the writes run in one database transaction that first locks the order row
     * (SELECT ... FOR UPDATE), so two overlapping deliveries of the same refund are serialized: the second
     * one waits for the first, reads the credit memos again inside the lock and finds the one just created.
     * The refund transaction (txn_id = refund id) is added only when it does not exist yet (a partial write
     * of an earlier version), and Magento links the credit memo to it (its transaction_id is the refund id,
     * see hasRefundCreditMemo()). When the credit memo fails, everything is rolled back, the admin gets a
     * critical notification and the failure is thrown, so the webhook answers 500 and Mercado Pago sends the
     * notification again.
     *
     * @param OrderInterface $order
     * @param string         $refundId
     * @param string|null    $mpAmountRefound
     *
     * @throws Exception When the credit memo cannot be created.
     *
     * @return array|null
     */
    public function refund(
        OrderInterface $order,
        $refundId,
        $mpAmountRefound = null
    ) {
        $invoices = $order->getInvoiceCollection();

        if (count($invoices) == 0) {
            return;
        }

        $resource = $order->getResource();
        $resource->beginTransaction();

        try {
            $this->lockOrder($resource, $order);

            if ($this->hasSavedRefundCreditMemo($resource, $order, $refundId)) {
                $resource->commit();

                return $this->getProcessedRefundResult($order, $refundId);
            }

            $result = $this->createRefundCreditMemo($order, $invoices, $refundId, $mpAmountRefound);
            $resource->commit();
        } catch (Exception $exc) {
            $resource->rollBack();
            $this->notifierPool->addCritical(
                __('Mercado Pago, refund notification'),
                __(
                    'The order %1, was refunded directly on Mercado Pago, but an error occured when refunding offline, you need to check order refunds and stock of sold items.',
                    $order->getIncrementId()
                )
            );

            throw $exc;
        }

        $order->addCommentToStatusHistory(__('Order refunded.'));

        return $result;
    }

    /**
     * Create the refund transaction (when missing) and the offline credit memo of a Mercado Pago refund.
     *
     * @param OrderInterface $order
     * @param iterable       $invoices
     * @param string         $refundId
     * @param string|null    $mpAmountRefound
     *
     * @throws Exception When the credit memo cannot be created.
     *
     * @return array|null
     */
    private function createRefundCreditMemo(OrderInterface $order, $invoices, $refundId, $mpAmountRefound)
    {
        foreach ($invoices as $invoice) {
            $invoice = $this->invoice->loadByIncrementId($invoice->getIncrementId());
            $creditMemo = $this->creditMemoFactory->createByOrder($order);

            $payment = $order->getPayment();
            $payment->setTransactionId($refundId);
            $payment->setIsTransactionClosed(true);

            if ($mpAmountRefound < $creditMemo->getBaseGrandTotal()) {
                $creditMemo->setItems([]);
            }

            // The refund transaction of a partial write (an earlier version saved it before the credit memo).
            if (!$this->hasRefundTransaction($order, $refundId)) {
                $payment->addTransaction(Transaction::TYPE_REFUND);
                $order->save();
            }

            $creditMemo->setState(1);
            $creditMemo->setBaseGrandTotal($mpAmountRefound);
            $creditMemo->setGrandTotal($mpAmountRefound);
            $creditMemo->addComment(__('Order refunded in Mercado Pago, refunded offline in the store.'));

            $this->creditMemoService->refund($creditMemo, false);

            return [
                'isInvalid'     => true,
                'code'          => 200,
                'msg'           => 'Refund notification for order refunded directly in Mercado Pago.',
                'description'   => __('The order %1, was refunded directly on Mercado Pago, you need to check stock of sold items.',
                $order->getIncrementId()),
            ];
        }

        return null;
    }

    /**
     * Lock the order row until the end of the current transaction, to serialize the refunds of the order.
     *
     * @param \Magento\Sales\Model\ResourceModel\Order $resource
     * @param OrderInterface                              $order
     *
     * @return void
     */
    private function lockOrder($resource, OrderInterface $order)
    {
        $resource->getConnection()->fetchOne(
            'SELECT entity_id FROM '.$resource->getMainTable().' WHERE entity_id = ? FOR UPDATE',
            [(int) $order->getEntityId()]
        );
    }

    /**
     * Whether the credit memo of a Mercado Pago refund is saved, read again from the database inside the
     * lock (a locking read: it sees what an overlapping delivery has just committed).
     *
     * @param \Magento\Sales\Model\ResourceModel\Order $resource
     * @param OrderInterface                              $order
     * @param string|null                                 $refundId
     *
     * @return bool
     */
    private function hasSavedRefundCreditMemo($resource, OrderInterface $order, $refundId)
    {
        if ($refundId === null || (string) $refundId === '') {
            return false;
        }

        return (int) $resource->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM '.$resource->getTable('sales_creditmemo')
                .' WHERE order_id = ? AND transaction_id = ? LOCK IN SHARE MODE',
            [(int) $order->getEntityId(), (string) $refundId]
        ) > 0;
    }

    /**
     * Result of a refund whose credit memo is already in Magento.
     *
     * The payment update that follows the credit memo (the status of the payment in Checkout Custom, the
     * child payments in Checkout Pro) is tracked apart, in the refund transaction: when it did not finish, the
     * resend resumes it (REFUND_PENDING_UPDATE); otherwise nothing is written (REFUND_ALREADY_PROCESSED).
     *
     * @param OrderInterface $order
     * @param string         $refundId
     *
     * @return array
     */
    protected function getProcessedRefundResult(OrderInterface $order, $refundId)
    {
        $transaction = $this->getRefundTransaction($order, $refundId);

        if ($transaction && !$transaction->getAdditionalInformation(self::REFUND_PAYMENT_UPDATED)) {
            return [
                'isInvalid' => true,
                'code'      => 200,
                'msg'       => self::REFUND_PENDING_UPDATE,
            ];
        }

        return [
            'isInvalid' => true,
            'code'      => 200,
            'msg'       => self::REFUND_ALREADY_PROCESSED,
        ];
    }

    /**
     * Record in the refund transaction that the payment update after the credit memo finished, after a
     * refund notification whose refund was created or resumed.
     *
     * @param mixed          $message  Message of the filterInvalidNotification() result.
     * @param OrderInterface $order
     * @param string|null    $refundId
     *
     * @return void
     */
    protected function markRefundPaymentUpdated($message, OrderInterface $order, $refundId)
    {
        if (!$this->isNotificationMessage($message, 'Refund notification for order refunded directly in Mercado Pago.')
            && !$this->isNotificationMessage($message, self::REFUND_PENDING_UPDATE)
        ) {
            return;
        }

        $transaction = $this->getRefundTransaction($order, $refundId);

        if ($transaction) {
            $transaction->setAdditionalInformation(self::REFUND_PAYMENT_UPDATED, true);
            $this->transaction->save($transaction);
        }
    }

    /**
     * Whether the order already has the credit memo of a Mercado Pago refund.
     *
     * Magento sets the transaction_id of an offline credit memo to the transaction id of the payment, which
     * refund() sets to the Mercado Pago refund id.
     *
     * @param OrderInterface $order
     * @param string|null    $refundId
     *
     * @return bool
     */
    protected function hasRefundCreditMemo(OrderInterface $order, $refundId)
    {
        if ($refundId === null || (string) $refundId === '') {
            return false;
        }

        foreach ($order->getCreditmemosCollection() ?: [] as $creditMemo) {
            if ((string) $creditMemo->getTransactionId() === (string) $refundId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the refund transaction of a Mercado Pago refund (txn_id = refund id) is already saved.
     *
     * @param OrderInterface $order
     * @param string         $refundId
     *
     * @return bool
     */
    protected function hasRefundTransaction(OrderInterface $order, $refundId)
    {
        return $this->getRefundTransaction($order, $refundId) !== null;
    }

    /**
     * The refund transaction of a Mercado Pago refund (txn_id = refund id), when it is saved.
     *
     * @param OrderInterface $order
     * @param string|null    $refundId
     *
     * @return \Magento\Sales\Api\Data\TransactionInterface|null
     */
    protected function getRefundTransaction(OrderInterface $order, $refundId)
    {
        if ($refundId === null || (string) $refundId === '') {
            return null;
        }

        $searchCriteria = $this->searchCriteria
            ->addFilter('txn_id', $refundId)
            ->addFilter('order_id', $order->getEntityId())
            ->addFilter('txn_type', Transaction::TYPE_REFUND)
            ->create();

        $items = $this->transaction->getList($searchCriteria)->getItems();

        return $items ? reset($items) : null;
    }

    /**
     * Answer a notification: validate the posted payload, then load and process the notification.
     *
     * The two steps are caught apart. Only the input validation (readNotificationPayload()) can answer
     * 4xx, through InvalidNotificationException. Anything thrown after it, while the notification is
     * loaded from the API or processed, is answered with a generic 500 whatever its class, including a
     * Magento InputException raised by internal code, so Mercado Pago sends the notification again and
     * no internal detail reaches the caller.
     *
     * @return ResultInterface
     */
    protected function answerNotification()
    {
        try {
            $payload = $this->readNotificationPayload();
        } catch (InvalidNotificationException $exc) {
            return $this->createInvalidNotificationResult($exc);
        }

        try {
            return $this->handleNotification($this->loadNotificationData($payload));
        } catch (Throwable $exc) {
            return $this->createNotificationErrorResult($exc);
        }
    }

    /**
     * Process the notification data loaded from the Mercado Pago API.
     *
     * Any failure is turned into a 500 by answerNotification(), never into 200.
     *
     * @param array $mercadopagoData
     *
     * @throws Throwable
     *
     * @return ResultInterface
     */
    abstract protected function handleNotification(array $mercadopagoData);

    /**
     * Validate the posted notification payload, without calling the Mercado Pago API.
     *
     * The posted body is only a trigger: the notification is read again from the API by its
     * notification_id. A payload that is not a JSON object or has no usable notification_id is
     * refused here, before the API call. The raw body is never logged: it is untrusted and can carry
     * payer data.
     *
     * @throws InvalidNotificationException When the payload or its notification_id is invalid.
     *
     * @return array The validated notification_id and store_id, as strings.
     */
    protected function readNotificationPayload(): array
    {
        $response = $this->getRequest()->getContent();

        try {
            $mercadopagoData = $this->json->unserialize($response);
        } catch (\InvalidArgumentException $exc) {
            $mercadopagoData = null;
        }

        if (!is_array($mercadopagoData)) {
            throw new InvalidNotificationException(
                __('The notification payload is not valid JSON.'),
                InvalidNotificationException::REASON_INVALID_PAYLOAD
            );
        }

        $notificationId = $mercadopagoData['notification_id'] ?? null;

        if ($notificationId === null || (is_string($notificationId) && trim($notificationId) === '')) {
            throw new InvalidNotificationException(
                __('The notification_id field is required.'),
                InvalidNotificationException::REASON_MISSING_NOTIFICATION_ID
            );
        }

        if (!$this->isValidNotificationId($notificationId)) {
            // Only the type and the length go to the log, never the value: it is untrusted input.
            throw new InvalidNotificationException(
                __('The notification_id field has an invalid format.'),
                InvalidNotificationException::REASON_INVALID_NOTIFICATION_ID,
                [
                    'notification_id_type'   => gettype($notificationId),
                    'notification_id_length' => is_string($notificationId) ? strlen($notificationId) : null,
                ]
            );
        }

        $storeId = $mercadopagoData['payments_metadata']['store_id'] ?? 1;

        if (!$this->isValidIdentifier($storeId)) {
            $storeId = 1;
        }

        return [
            'notification_id' => (string) $notificationId,
            'store_id'        => (string) $storeId,
        ];
    }

    /**
     * Load the notification data from the Mercado Pago API, for a payload already validated.
     *
     * @param array $payload Result of readNotificationPayload().
     *
     * @return array
     */
    protected function loadNotificationData(array $payload): array
    {
        $this->logger->debug([
            'action'          => 'notification_received',
            'notification_id' => $payload['notification_id'],
        ]);

        return $this->mpApiNotification->get($payload['notification_id'], $payload['store_id']);
    }

    /**
     * Whether a notification_id has the format Mercado Pago sends (for example P-123 or TP-123).
     *
     * Only letters, digits, "-" and "_" are accepted: the id goes into the API path, so "/", ".", "?",
     * "#" or "%" could point the authenticated call to another endpoint.
     *
     * @param mixed $value
     *
     * @return bool
     */
    protected function isValidNotificationId($value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }

        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $value) === 1;
    }

    /**
     * Whether a notification identifier is a non-empty string or an integer.
     *
     * @param mixed $value
     *
     * @return bool
     */
    protected function isValidIdentifier($value): bool
    {
        if (is_int($value)) {
            return true;
        }

        return is_string($value) && trim($value) !== '';
    }

    /**
     * Build the 400 response for a notification payload refused by readNotificationPayload().
     *
     * The message is one of the fixed phrases of the validation, never built from the payload. The log
     * gets the action, the status code and the controlled reason of the exception.
     *
     * @param InvalidNotificationException $exc
     *
     * @return ResultInterface
     */
    protected function createInvalidNotificationResult(InvalidNotificationException $exc)
    {
        $this->logger->debug(
            array_merge(
                [
                    'action' => 'notification_error',
                    'code'   => self::HTTP_BAD_REQUEST,
                    'reason' => $exc->getReason(),
                ],
                $exc->getLogContext()
            )
        );

        return $this->createResult(
            self::HTTP_BAD_REQUEST,
            [
                'error'   => self::HTTP_BAD_REQUEST,
                'message' => $exc->getMessage(),
            ]
        );
    }

    /**
     * Build the 500 response for a notification that could not be processed.
     *
     * Used for every failure after the input validation, whatever the exception class, so Mercado Pago
     * never receives 200 (or a 4xx) for a notification that was not processed and sends it again.
     * Neither the response nor the log carries the exception message, which can contain the body
     * returned by the API or internal details: the log gets the action, the status code, a controlled
     * reason and the exception class, as the status reconciliation crons do.
     *
     * @param Throwable $exc
     *
     * @return ResultInterface
     */
    protected function createNotificationErrorResult(Throwable $exc)
    {
        $this->logger->debug(
            [
                'action'          => 'notification_error',
                'code'            => self::HTTP_INTERNAL_ERROR,
                'reason'          => $exc instanceof \Error ? 'php_error' : 'processing_failed',
                'exception_class' => get_class($exc),
            ]
        );

        return $this->createResult(
            self::HTTP_INTERNAL_ERROR,
            [
                'error'   => self::HTTP_INTERNAL_ERROR,
                'message' => 'Failed to process the notification.',
            ]
        );
    }

    /**
     * Whether the message of a filterInvalidNotification() result is the given text.
     *
     * The message can be a string, a Phrase or an array (412 for a closed order); only text is compared.
     *
     * @param mixed  $message
     * @param string $expected
     *
     * @return bool
     */
    protected function isNotificationMessage($message, string $expected): bool
    {
        if ($message instanceof \Magento\Framework\Phrase) {
            $message = $message->render();
        }

        return is_string($message) && $message === $expected;
    }
}
