<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Api;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use MercadoPago\AdbPayment\Api\PayInfoManagementInterface;

/**
 * Model for payment details.
 */
class PayInfoManagement implements PayInfoManagementInterface
{
    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var CheckoutSession
     */
    protected $checkoutSession;

    /**
     * @var UserContextInterface
     */
    protected $userContext;

    /**
     * PayInfoManagement constructor.
     *
     * @param OrderRepositoryInterface $orderRepository
     * @param CheckoutSession          $checkoutSession
     * @param UserContextInterface     $userContext
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        CheckoutSession $checkoutSession,
        UserContextInterface $userContext
    ) {
        $this->orderRepository = $orderRepository;
        $this->checkoutSession = $checkoutSession;
        $this->userContext = $userContext;
    }

    /**
     * Payment Information.
     *
     * @param int $orderId
     *
     * @throws NoSuchEntityException
     *
     * @return array
     */
    public function paymentInformation(
        $orderId
    ) {
        $info = [];
        $order = $this->getAuthorizedOrder($orderId);
        $payment = $order->getPayment();

        if ($payment->getMethod() === 'mercadopago_adbpayment_checkout_pro') {
            $info['data'] = [
                'id'            => $order->getPayment()->getAdditionalInformation('id'),
                'init_point'    => $order->getPayment()->getAdditionalInformation('init_point'),
            ];
        }

        return $info;
    }

    /**
     * Get the order only when it belongs to the current requester.
     *
     * The order is accessible when it is the last order placed in the current
     * checkout session or when it belongs to the authenticated customer.
     * Any other case is reported exactly like a nonexistent order.
     *
     * @param mixed $orderId
     *
     * @throws NoSuchEntityException
     *
     * @return OrderInterface
     */
    private function getAuthorizedOrder($orderId)
    {
        $orderId = $this->normalizeId($orderId);

        if ($orderId === null) {
            throw $this->createOrderNotFoundException();
        }

        $isLastPlacedOrder = $orderId === $this->normalizeId($this->checkoutSession->getLastOrderId());
        $customerId = $this->getCurrentCustomerId();

        if (!$isLastPlacedOrder && !$customerId) {
            throw $this->createOrderNotFoundException();
        }

        try {
            $order = $this->orderRepository->get($orderId);
        } catch (NoSuchEntityException $e) {
            // Magento's order Authorization plugin rejects another customer's order with its own
            // message; answer every unavailable order with the same response.
            throw $this->createOrderNotFoundException();
        }

        if (!$isLastPlacedOrder && $this->normalizeId($order->getCustomerId()) !== $customerId) {
            throw $this->createOrderNotFoundException();
        }

        return $order;
    }

    /**
     * Get the id of the authenticated customer, if any.
     *
     * @return int|null
     */
    private function getCurrentCustomerId()
    {
        if ((int) $this->userContext->getUserType() !== UserContextInterface::USER_TYPE_CUSTOMER) {
            return null;
        }

        return $this->normalizeId($this->userContext->getUserId());
    }

    /**
     * Normalize an entity id, returning null for anything that is not a positive integer.
     *
     * @param mixed $id
     *
     * @return int|null
     */
    private function normalizeId($id)
    {
        if (is_string($id) && ctype_digit($id)) {
            $id = (int) $id;
        }

        if (!is_int($id) || $id <= 0) {
            return null;
        }

        return $id;
    }

    /**
     * Create the same exception the order repository throws for a missing order.
     *
     * @return NoSuchEntityException
     */
    private function createOrderNotFoundException()
    {
        return new NoSuchEntityException(
            __("The entity that was requested doesn't exist. Verify the entity and try again.")
        );
    }
}
