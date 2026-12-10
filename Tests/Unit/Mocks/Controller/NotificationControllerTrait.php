<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Mocks\Controller;

use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Json as JsonResult;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\View\Result\PageFactory;
use Magento\Payment\Model\Method\Logger;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Api\Data\TransactionSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\OrderRepository;
use Magento\Sales\Model\Service\CreditmemoService;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Gateway\Response\FetchPaymentHandler;
use MercadoPago\AdbPayment\Model\Console\Command\Notification\CheckoutProAddChildPayment;
use MercadoPago\AdbPayment\Model\Console\Command\Notification\FetchStatus;
use MercadoPago\AdbPayment\Model\MPApi\Notification;
use MercadoPago\AdbPayment\Model\Notification\AppliedPaymentChecker;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Builds a notification controller (Controller/MpIndex subclasses) with mocked dependencies and
 * records the HTTP code and data of the JSON result it returns.
 */
trait NotificationControllerTrait
{
    /** @var HttpRequest|MockObject */
    protected $request;

    /** @var Notification|MockObject */
    protected $mpApiNotification;

    /** @var TransactionRepositoryInterface|MockObject */
    protected $transactionRepository;

    /** @var OrderRepository|MockObject */
    protected $orderRepository;

    /** @var FetchStatus|MockObject */
    protected $fetchStatus;

    /**
     * Order that a real FetchStatus loads, when set before buildController(); otherwise FetchStatus is
     * a mock.
     *
     * @var Order|MockObject|null
     */
    protected $fetchedOrder = null;

    /**
     * Order that a real CheckoutProAddChildPayment loads, when set before buildController(); otherwise
     * CheckoutProAddChildPayment is a mock.
     *
     * @var Order|MockObject|null
     */
    protected $addChildOrder = null;

    /** @var array Filters of each search criteria built by the controller, by object hash. */
    protected $criteriaFilters = [];

    /** @var array [type, txn_id] of the transactions added by MpIndex::refund() (see simulateRefunds()). */
    protected $refundTransactions = [];

    /** @var array Credit memos saved so far (see simulateRefunds()). */
    protected $creditMemos = [];

    /** @var int How many next credit memos fail (see simulateRefunds()). */
    protected $creditMemoFailures = 0;

    /** @var int Saves of the order by MpIndex::refund() (see simulateRefunds()). */
    protected $orderSaves = 0;

    /** @var array Refund ids whose refund transaction records the payment update (mp_payment_updated). */
    protected $refundUpdated = [];

    /** @var int Saves of a refund transaction (see willFindTransactions()). */
    protected $transactionSaves = 0;

    /** @var callable|null Called once when MpIndex::refund() locks the order (an overlapping delivery). */
    protected $onOrderLock = null;

    /** @var int Order locks taken by MpIndex::refund(). */
    protected $orderLocks = 0;

    /** @var Config|MockObject */
    protected $config;

    /** @var NotifierInterface|MockObject */
    protected $notifier;

    /** @var CheckoutProAddChildPayment|MockObject */
    protected $addChildPayment;

    /** @var CreditmemoFactory|MockObject */
    protected $creditMemoFactory;

    /** @var CreditmemoService|MockObject */
    protected $creditMemoService;

    /** @var Invoice|MockObject */
    protected $invoice;

    /** @var Logger|MockObject */
    protected $logger;

    /** @var array */
    protected $logged = [];

    /** @var int|null */
    protected $resultCode;

    /** @var mixed */
    protected $resultData;

    /**
     * @param string $controllerClass
     * @param string|null $body
     * @param bool $isPost
     *
     * @return mixed
     */
    protected function buildController($controllerClass, $body, $isPost = true)
    {
        $this->request = $this->createMock(HttpRequest::class);
        $this->request->method('isPost')->willReturn($isPost);
        $this->request->method('getContent')->willReturn($body);

        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($this->request);

        $jsonResult = $this->createMock(JsonResult::class);
        $jsonResult->method('setHttpResponseCode')->willReturnCallback(
            function ($code) use ($jsonResult) {
                $this->resultCode = $code;

                return $jsonResult;
            }
        );
        $jsonResult->method('setData')->willReturnCallback(
            function ($data) use ($jsonResult) {
                $this->resultData = $data;

                return $jsonResult;
            }
        );
        $resultJsonFactory = $this->createMock(JsonFactory::class);
        $resultJsonFactory->method('create')->willReturn($jsonResult);

        $searchCriteria = $this->createMock(SearchCriteriaBuilder::class);
        $pendingFilters = [];
        $searchCriteria->method('addFilter')->willReturnCallback(
            function ($field, $value) use (&$pendingFilters, $searchCriteria) {
                $pendingFilters[$field] = $value;

                return $searchCriteria;
            }
        );
        $searchCriteria->method('create')->willReturnCallback(
            function () use (&$pendingFilters) {
                $criteria = $this->createMock(SearchCriteria::class);
                $this->criteriaFilters[spl_object_hash($criteria)] = $pendingFilters;
                $pendingFilters = [];

                return $criteria;
            }
        );

        $this->logger = $this->createMock(Logger::class);
        $this->logger->method('debug')->willReturnCallback(
            function ($data) {
                $this->logged[] = $data;
            }
        );

        $this->mpApiNotification = $this->createMock(Notification::class);
        $this->transactionRepository = $this->createMock(TransactionRepositoryInterface::class);
        $this->orderRepository = $this->createMock(OrderRepository::class);
        $this->fetchStatus = $this->fetchedOrder
            ? $this->createFetchStatus($this->fetchedOrder)
            : $this->createMock(FetchStatus::class);
        $this->config = $this->createMock(Config::class);
        $this->notifier = $this->createMock(NotifierInterface::class);
        $this->addChildPayment = $this->addChildOrder
            ? new CheckoutProAddChildPayment($this->createMock(Logger::class), $this->addChildOrder)
            : $this->createMock(CheckoutProAddChildPayment::class);
        $this->creditMemoFactory = $this->createMock(CreditmemoFactory::class);
        $this->creditMemoService = $this->createMock(CreditmemoService::class);
        $this->invoice = $this->createMock(Invoice::class);

        return new $controllerClass(
            $this->config,
            $context,
            new Json(),
            $searchCriteria,
            $this->transactionRepository,
            $this->orderRepository,
            $this->createMock(PageFactory::class),
            $resultJsonFactory,
            $this->logger,
            $this->fetchStatus,
            $this->notifier,
            $this->creditMemoFactory,
            $this->creditMemoService,
            $this->invoice,
            $this->addChildPayment,
            $this->mpApiNotification,
            new AppliedPaymentChecker()
        );
    }

    /**
     * Make buildController() use a real FetchStatus, which loads the returned order (state new) and
     * updates its payment; the update throws the given failure, when there is one.
     *
     * @param \Exception|null $updateFailure
     * @param bool            $updated       Whether the payment update must run (once) or never.
     *
     * @return Order|MockObject
     */
    protected function orderFetchedByARealFetchStatus($updateFailure = null, $updated = true)
    {
        $payment = $this->createMock(Payment::class);
        $payment->expects($updated ? $this->once() : $this->never())->method('update')->with(true)->willReturnCallback(
            function () use ($updateFailure, $payment) {
                if ($updateFailure) {
                    throw $updateFailure;
                }

                return $payment;
            }
        );

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(10);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getState')->willReturn(Order::STATE_NEW);
        $order->method('getIncrementId')->willReturn('000000010');
        $this->fetchedOrder = $order;

        return $order;
    }

    /**
     * A real FetchStatus that loads the given order.
     *
     * The constructor arguments are built from their types, so the tests do not depend on how FetchStatus
     * reads and saves the order: the order itself (Order::load() and Order::save()), or a repository or a
     * factory that return it and save it.
     *
     * @param Order|MockObject $order
     *
     * @return FetchStatus
     */
    protected function createFetchStatus($order)
    {
        $order->method('load')->willReturnSelf();
        $arguments = [];

        foreach ((new \ReflectionMethod(FetchStatus::class, '__construct'))->getParameters() as $parameter) {
            $type = $parameter->getType() ? $parameter->getType()->getName() : null;

            switch ($type) {
                case Order::class:
                    $arguments[] = $order;
                    break;
                case OrderRepositoryInterface::class:
                    $repository = $this->createMock(OrderRepositoryInterface::class);
                    $repository->method('get')->willReturn($order);
                    $repository->method('save')->willReturnCallback(
                        function ($savedOrder) {
                            return $savedOrder->save();
                        }
                    );
                    $arguments[] = $repository;
                    break;
                case OrderFactory::class:
                    $factory = $this->createMock(OrderFactory::class);
                    $factory->method('create')->willReturn($order);
                    $arguments[] = $factory;
                    break;
                default:
                    $arguments[] = $this->createMock($type);
            }
        }

        return new FetchStatus(...$arguments);
    }

    /**
     * Make buildController() use a real CheckoutProAddChildPayment, which loads the returned order and
     * updates its payment; the update throws the given failure, when there is one.
     *
     * @param \Exception|null $updateFailure
     *
     * @return Order|MockObject
     */
    protected function orderOfARealAddChildPayment($updateFailure = null)
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('update')->willReturnCallback(
            function () use ($updateFailure, $payment) {
                if ($updateFailure) {
                    throw $updateFailure;
                }

                return $payment;
            }
        );

        $order = $this->createMock(Order::class);
        $order->method('load')->willReturnSelf();
        $order->method('getId')->willReturn(10);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getState')->willReturn(Order::STATE_NEW);
        $this->addChildOrder = $order;

        return $order;
    }

    /**
     * Simulate the refund data of order 10 in Magento: the refund transactions and the credit memos saved
     * so far, kept in the test between two builds of the controller (a resend of the notification).
     *
     * MpIndex::refund() adds the refund transaction with the transaction id of the payment (the Mercado
     * Pago refund id); CreditmemoService::refund() fails $creditMemoFailures times, then saves a credit memo
     * whose transaction_id is that refund id, as Magento does for an offline credit memo.
     *
     * @param Order|MockObject $order The order of the notification, with getEntityId() 10.
     *
     * @return void
     */
    protected function simulateRefunds($order)
    {
        $payment = $this->createMock(Payment::class);
        $transactionId = null;
        $payment->method('setTransactionId')->willReturnCallback(
            function ($value) use (&$transactionId, $payment) {
                $transactionId = $value;

                return $payment;
            }
        );
        $payment->method('addTransaction')->willReturnCallback(
            function ($type) use (&$transactionId) {
                $this->refundTransactions[] = [$type, $transactionId];

                return null;
            }
        );
        $order->method('getPayment')->willReturn($payment);

        $invoice = $this->createMock(Invoice::class);
        $invoice->method('getIncrementId')->willReturn('000000010');
        $order->method('getInvoiceCollection')->willReturn([$invoice]);
        $this->invoice->method('loadByIncrementId')->willReturn($invoice);
        $order->method('getCreditmemosCollection')->willReturnCallback(
            function () {
                return $this->creditMemos;
            }
        );
        $order->method('save')->willReturnCallback(
            function () use ($order) {
                $this->orderSaves++;

                return $order;
            }
        );

        $order->method('getResource')->willReturn($this->orderResource());

        $this->creditMemoFactory->method('createByOrder')->willReturnCallback(
            function () {
                $creditMemo = $this->createMock(Creditmemo::class);
                $creditMemo->method('getBaseGrandTotal')->willReturn(100.0);

                return $creditMemo;
            }
        );
        $this->creditMemoService->method('refund')->willReturnCallback(
            function ($creditMemo) use (&$transactionId) {
                if ($this->creditMemoFailures > 0) {
                    $this->creditMemoFailures--;

                    throw new \Exception('Could not save the credit memo');
                }

                $this->creditMemos[] = $this->creditMemoOf($transactionId);

                return $creditMemo;
            }
        );
    }

    /**
     * Order resource of simulateRefunds(): its transaction keeps or discards the refund transactions and
     * the credit memos written inside it, the order lock (FOR UPDATE) calls $onOrderLock once, and the
     * credit memos are read again from $creditMemos.
     *
     * @return \Magento\Sales\Model\ResourceModel\Order|MockObject
     */
    protected function orderResource()
    {
        $snapshots = [];
        $resource = $this->createMock(\Magento\Sales\Model\ResourceModel\Order::class);
        $resource->method('beginTransaction')->willReturnCallback(
            function () use (&$snapshots, $resource) {
                $snapshots[] = [count($this->refundTransactions), count($this->creditMemos)];

                return $resource;
            }
        );
        $resource->method('commit')->willReturnCallback(
            function () use (&$snapshots, $resource) {
                array_pop($snapshots);

                return $resource;
            }
        );
        $resource->method('rollBack')->willReturnCallback(
            function () use (&$snapshots, $resource) {
                [$transactions, $creditMemos] = array_pop($snapshots);
                $this->refundTransactions = array_slice($this->refundTransactions, 0, $transactions);
                $this->creditMemos = array_slice($this->creditMemos, 0, $creditMemos);

                return $resource;
            }
        );
        $resource->method('getMainTable')->willReturn('sales_order');
        $resource->method('getTable')->willReturnArgument(0);

        $connection = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connection->method('fetchOne')->willReturnCallback(
            function ($sql, $bind) {
                if (strpos($sql, 'FROM sales_order ') !== false && strpos($sql, 'FOR UPDATE') !== false) {
                    $this->orderLocks++;
                    if ($this->onOrderLock) {
                        $onOrderLock = $this->onOrderLock;
                        $this->onOrderLock = null;
                        $onOrderLock();
                    }

                    return $bind[0];
                }

                return count(array_filter(
                    $this->creditMemos,
                    function ($creditMemo) use ($bind) {
                        return (string) $creditMemo->getTransactionId() === (string) $bind[1];
                    }
                ));
            }
        );
        $resource->method('getConnection')->willReturn($connection);

        return $resource;
    }

    /**
     * A saved credit memo of the given Mercado Pago refund.
     *
     * @param string $refundId
     *
     * @return Creditmemo|MockObject
     */
    protected function creditMemoOf($refundId)
    {
        $creditMemo = $this->createMock(Creditmemo::class);
        $creditMemo->method('getTransactionId')->willReturn($refundId);

        return $creditMemo;
    }

    /**
     * Refund transaction ids saved so far by simulateRefunds().
     *
     * @return array
     */
    protected function refundTransactionIds()
    {
        return array_values(array_map(
            function ($transaction) {
                return $transaction[1];
            },
            array_filter(
                $this->refundTransactions,
                function ($transaction) {
                    return $transaction[0] === Transaction::TYPE_REFUND;
                }
            )
        ));
    }

    /**
     * A payment whose additional information is what the real FetchPaymentHandler saved for the given
     * notification data (the payment update of an earlier delivery of the same notification).
     *
     * @param array $mercadopagoData
     *
     * @return Payment|MockObject
     */
    protected function paymentAppliedFrom(array $mercadopagoData)
    {
        $information = [];
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            function ($key = null) use (&$information) {
                return $key === null ? $information : ($information[$key] ?? null);
            }
        );
        $payment->method('setAdditionalInformation')->willReturnCallback(
            function ($key, $value) use (&$information, $payment) {
                $information[$key] = $value;

                return $payment;
            }
        );

        // An order already captured: the handler only saves the status and the payments.
        $handledOrder = $this->createMock(Order::class);
        $handledOrder->method('getStatus')->willReturn(Order::STATE_PROCESSING);
        $payment->method('getOrder')->willReturn($handledOrder);

        $paymentDataObject = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDataObject->method('getPayment')->willReturn($payment);

        (new FetchPaymentHandler())->handle(['payment' => $paymentDataObject], $mercadopagoData);

        return $payment;
    }

    /**
     * Payments of a notification, as the Mercado Pago API returns them.
     *
     * @param string $status
     * @param string $statusDetail
     * @param array  $ids
     *
     * @return array
     */
    protected function notifiedPayments($status, $statusDetail, array $ids = ['194337529306'])
    {
        $payments = [];

        foreach ($ids as $id) {
            $payments[] = [
                'id'                  => $id,
                'payment_method_id'   => 'pix',
                'total_amount'        => 115.0,
                'paid_amount'         => $status === 'approved' ? 115.0 : 0,
                'status'              => $status,
                'status_detail'       => $statusDetail,
                'payment_method_info' => [
                    'last_four_digits' => '',
                    'installments'     => 1,
                ],
            ];
        }

        return $payments;
    }

    /**
     * Assert that nothing written to the payment log contains the given text.
     *
     * @param string $text
     *
     * @return void
     */
    protected function assertLogDoesNotContain($text)
    {
        $this->assertStringNotContainsString($text, json_encode($this->logged, JSON_UNESCAPED_UNICODE));
    }

    /**
     * A saved refund transaction, whose mp_payment_updated flag is kept in $refundUpdated.
     *
     * @param string $txnId
     *
     * @return Transaction|MockObject
     */
    protected function refundTransaction($txnId)
    {
        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getTxnId')->willReturn($txnId);
        $transaction->method('getAdditionalInformation')->willReturnCallback(
            function ($key = null) use ($txnId) {
                return $key === 'mp_payment_updated' ? ($this->refundUpdated[$txnId] ?? null) : null;
            }
        );
        $transaction->method('setAdditionalInformation')->willReturnCallback(
            function ($key, $value) use ($txnId, $transaction) {
                if ($key === 'mp_payment_updated') {
                    $this->refundUpdated[$txnId] = $value;
                }

                return $transaction;
            }
        );

        return $transaction;
    }

    /**
     * Make the transaction lookup return the given transactions; a lookup of refund transactions
     * (txn_type refund, see MpIndex::hasRefundTransaction()) returns the ones saved by simulateRefunds().
     *
     * @param array $transactions
     *
     * @return void
     */
    protected function willFindTransactions(array $transactions)
    {
        $this->transactionRepository->method('save')->willReturnCallback(
            function ($transaction) {
                $this->transactionSaves++;

                return $transaction;
            }
        );

        $this->transactionRepository->method('getList')->willReturnCallback(
            function ($criteria) use ($transactions) {
                $filters = $this->criteriaFilters[spl_object_hash($criteria)] ?? [];
                $items = $transactions;

                if (($filters['txn_type'] ?? null) === Transaction::TYPE_REFUND) {
                    $items = [];
                    foreach ($this->refundTransactionIds() as $txnId) {
                        if ((string) $txnId === (string) $filters['txn_id']) {
                            $items[] = $this->refundTransaction($txnId);
                        }
                    }
                }

                $searchResult = $this->createMock(TransactionSearchResultInterface::class);
                $searchResult->method('getItems')->willReturn($items);

                return $searchResult;
            }
        );
    }
}
