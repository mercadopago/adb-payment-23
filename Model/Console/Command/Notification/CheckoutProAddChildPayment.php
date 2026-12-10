<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Console\Command\Notification;

use Exception;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment\Transaction;
use MercadoPago\AdbPayment\Model\Console\Command\AbstractModel;

/**
 * Model for Command lines to add child transaction in Checkout Pro.
 */
class CheckoutProAddChildPayment extends AbstractModel
{
    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var Order
     */
    protected $order;

    /**
     * @param Logger $logger
     * @param Order  $order
     */
    public function __construct(
        Logger $logger,
        Order $order
    ) {
        parent::__construct(
            $logger
        );
        $this->order = $order;
    }

    /**
     * Whether add() throws a failure instead of only printing it.
     *
     * @var bool
     */
    private $throwFailure = false;

    /**
     * Add the child payment for a webhook notification.
     *
     * Same as add(), but a failure (for example a timeout of the Mercado Pago API in the payment update) is
     * thrown instead of being printed, so the notification controller answers 500 and Mercado Pago sends the
     * notification again; the order is not saved after the failure. The child transaction saved before the
     * update is added again with the same txn_id on the resend, which Magento reuses. The console command
     * keeps calling add(), which only prints the failure.
     *
     * @param int    $orderId
     * @param string $childTransaction
     *
     * @throws Exception When the child transaction or the payment update fails.
     *
     * @return void
     */
    public function addFromNotification($orderId, $childTransaction)
    {
        $this->throwFailure = true;

        try {
            $this->add($orderId, $childTransaction);
        } finally {
            $this->throwFailure = false;
        }
    }

    /**
     * Command Add.
     *
     * @param int    $orderId
     * @param string $childTransaction
     *
     * @return void
     */
    public function add($orderId, $childTransaction)
    {
        $this->writeln('Init Fetch Checkout Pro Payments');

        /** @var Order $order */
        $order = $this->order->load($orderId);

        $payment = $order->getPayment();

        $preferenceId = $order->getExtOrderId();

        try {
            $payment->setTransactionId($childTransaction);
            $payment->setParentTransactionId($preferenceId);
            $payment->setIsTransactionClosed(false);
            $payment->setShouldCloseParentTransaction(true);
            $payment->addTransaction(\Magento\Sales\Model\Order\Payment\Transaction::TYPE_AUTH);
            $order->save();
            $payment->update(true);
        } catch (Exception $exc) {
            $this->writeln('<error>'.$exc->getMessage().'</error>');

            if ($this->throwFailure) {
                throw $exc;
            }
        }

        if ($order->getState() === Order::STATE_PAYMENT_REVIEW) {
            if(
                $order->getStatus() === Order::STATE_CLOSED
                || $order->getStatus() === Order::STATE_PROCESSING
                || $order->getStatus() === Order::STATE_COMPLETE
            ) {
                $order = $payment->getOrder();
                $order->setState($order->getStatus());
            } else {
                $order = $payment->getOrder();
                $order->setState(Order::STATE_NEW);
                $order->setStatus('pending');
            }
        }

        $this->writeln(
            '<info>'.
            __(
                'Order %1 - Increment Id %2 - state %3',
                $orderId,
                $order->getIncrementId(),
                $order->getState()
            )
            .'</info>'
        );

        $order->save();

        $this->writeln(__('Finished'));
    }
}
