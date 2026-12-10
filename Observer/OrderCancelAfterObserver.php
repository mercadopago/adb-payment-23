<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Observer;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Magento\Sales\Model\Order\Payment\Transaction;
use MercadoPago\AdbPayment\Model\Console\Command\Adminstrative\PaymentExpiration;

/**
 * Observer Class from Order Cancel.
 *
 * Expires the order preference on Mercado Pago and records the expiration on the payment. When the
 * order carries DEFER_PREFERENCE_EXPIRATION (the Checkout Pro cancellation cron, which cancels inside a
 * transaction with the order row locked), the request to Mercado Pago is not made here: the preference
 * id is left in PREFERENCE_TO_EXPIRE and the caller expires it after the commit.
 */
class OrderCancelAfterObserver implements ObserverInterface
{
    /**
     * Order data (not saved): expire the preference after the cancellation is committed.
     */
    public const DEFER_PREFERENCE_EXPIRATION = 'mp_defer_preference_expiration';

    /**
     * Order data (not saved): preference to expire, set when the expiration was deferred.
     */
    public const PREFERENCE_TO_EXPIRE = 'mp_preference_to_expire';

    /**
     * @var SearchCriteriaBuilder
     */
    protected $searchCriteria;

    /**
     * @var TransactionRepositoryInterface
     */
    protected $transactions;

    /**
     * @var PaymentExpiration
     */
    protected $paymentExpiration;

    /**
     * @param SearchCriteriaBuilder          $searchCriteria
     * @param TransactionRepositoryInterface $transactions
     * @param PaymentExpiration              $paymentExpiration
     */
    public function __construct(
        SearchCriteriaBuilder $searchCriteria,
        TransactionRepositoryInterface $transactions,
        PaymentExpiration $paymentExpiration
    ) {
        $this->searchCriteria = $searchCriteria;
        $this->transactions = $transactions;
        $this->paymentExpiration = $paymentExpiration;
    }

    /**
     * Excecute convert finance cost.
     *
     * @param Observer $observer
     *
     * @return void
     */
    public function execute(Observer $observer)
    {
        /* @var \Magento\Sales\Model\Order $order */
        $order = $observer->getEvent()->getData('order');

        $payment = $order->getPayment();

        $amount = $order->getBaseGrandTotal();

        $orderId = $order->getId();
        $storeId = $order->getStoreId();

        $searchCriteria = $this->searchCriteria
            ->addFilter('order_id', $orderId)
            ->addFilter('txn_type', 'order')
            ->create();

        /** @var TransactionRepositoryInterface $transaction */
        $transaction = $this->transactions->getList($searchCriteria)->getFirstItem();

        $transactionId = $transaction->getTxnId();

        if ($transactionId) {
            if ($order->getData(self::DEFER_PREFERENCE_EXPIRATION)) {
                $order->setData(self::PREFERENCE_TO_EXPIRE, $transactionId);
            } else {
                $this->paymentExpiration->expire($transactionId, $storeId);
            }

            $payment->setTransactionId($transactionId.'-expire');
            $payment->setPreparedMessage(__('Order Canceled.'));
            $payment->setIsTransactionPending(false);
            $payment->setIsTransactionDenied(true);
            $payment->setAmountCanceled($amount);
            $payment->setBaseAmountCanceled($amount);
            $payment->setShouldCloseParentTransaction(true);
            $payment->addTransaction(Transaction::TYPE_VOID);
            $payment->save();

            $comment = __('Order Canceled.');
            $order->addStatusHistoryComment($comment, $payment->getOrder()->getStatus());
            $order->save();
        }
    }
}
