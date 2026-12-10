<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Gateway\Command;

use Magento\Payment\Gateway\Command\CommandException;
use Magento\Payment\Gateway\Command\CommandPoolInterface;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Gateway\ErrorMapper\ErrorMessageMapperInterface;
use Magento\Payment\Gateway\Http\ClientInterface;
use Magento\Payment\Gateway\Http\TransferFactoryInterface;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Payment\Gateway\Response\HandlerInterface;
use Magento\Payment\Gateway\Validator\ResultInterface;
use Magento\Payment\Gateway\Validator\ValidatorInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Class PaymentCommand - Executes the payment creation command with the order creation call.
 */
class PaymentCommand implements CommandInterface
{
    /**
     * Log reason of a payment created at Mercado Pago whose order was not placed.
     */
    public const ORPHAN_PAYMENT_REASON = 'payment_created_without_order';

    /**
     * Log reason of a response of an existing order whose handling failed.
     */
    public const HANDLER_FAILED_REASON = 'response_handler_failed';

    /**
     * @var CommandPoolInterface
     */
    protected $commandPool;

    /**
     * @var BuilderInterface
     */
    protected $requestBuilder;

    /**
     * @var TransferFactoryInterface
     */
    protected $transferFactory;

    /**
     * @var ClientInterface
     */
    protected $client;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var HandlerInterface
     */
    protected $handler;

    /**
     * @var ValidatorInterface
     */
    protected $validator;

    /**
     * @var ErrorMessageMapperInterface
     */
    protected $errorMessageMapper;

    /**
     * @param CommandPoolInterface             $commandPool
     * @param BuilderInterface                 $requestBuilder
     * @param TransferFactoryInterface         $transferFactory
     * @param ClientInterface                  $client
     * @param LoggerInterface                  $logger
     * @param HandlerInterface                 $handler
     * @param ValidatorInterface               $validator
     * @param ErrorMessageMapperInterface|null $errorMessageMapper
     */
    public function __construct(
        CommandPoolInterface $commandPool,
        BuilderInterface $requestBuilder,
        TransferFactoryInterface $transferFactory,
        ClientInterface $client,
        LoggerInterface $logger,
        HandlerInterface $handler = null,
        ValidatorInterface $validator = null,
        ErrorMessageMapperInterface $errorMessageMapper = null
    ) {
        $this->commandPool = $commandPool;
        $this->requestBuilder = $requestBuilder;
        $this->transferFactory = $transferFactory;
        $this->client = $client;
        $this->handler = $handler;
        $this->validator = $validator;
        $this->logger = $logger;
        $this->errorMessageMapper = $errorMessageMapper;
    }

    /**
     * Execute.
     *
     * @param array $commandSubject
     *
     * @return void
     */
    public function execute(array $commandSubject)
    {
        $transferO = $this->transferFactory->create(
            $this->requestBuilder->build($commandSubject)
        );

        $response = $this->client->placeRequest($transferO);
        if ($this->validator !== null) {
            $result = $this->validator->validate(
                array_merge($commandSubject, ['response' => $response])
            );
            if (!$result->isValid()) {
                $this->processErrors($result);
            }
        }

        if ($this->handler) {
            try {
                $this->handler->handle(
                    $commandSubject,
                    $response
                );
            } catch (Throwable $exc) {
                $this->logHandlerFailure($commandSubject, $response, $exc);

                throw $exc;
            }
        }
    }

    /**
     * Log a response of Mercado Pago that could not be handled.
     *
     * When the order is not saved yet (checkout), the payment already exists at Mercado Pago
     * and the failure rolls the order back: the payment is left without an order, so the log
     * keeps its id. Only a controlled reason, the ids, the exception class and the place of
     * the failure are logged, never the exception message nor the response body.
     *
     * @param array     $commandSubject
     * @param array     $response
     * @param Throwable $exc
     *
     * @return void
     */
    protected function logHandlerFailure(array $commandSubject, array $response, Throwable $exc)
    {
        $orderId = $this->getOrderId($commandSubject);

        $this->logger->critical(
            $orderId === null
                ? 'MercadoPago: payment created at Mercado Pago without an order'
                : 'MercadoPago: the response of Mercado Pago could not be handled',
            [
                'reason'            => $orderId === null ? self::ORPHAN_PAYMENT_REASON : self::HANDLER_FAILED_REASON,
                'order_id'          => $orderId,
                'mp_payment_id'     => $response['id'] ?? null,
                'mp_status'         => $response['status'] ?? null,
                'payment_method_id' => $response['payment_method_id'] ?? null,
                'exception'         => get_class($exc),
                'file'              => basename($exc->getFile()),
                'line'              => $exc->getLine(),
            ]
        );
    }

    /**
     * Get the id of the order, or null when the order is not saved yet.
     *
     * @param array $commandSubject
     *
     * @return int|string|null
     */
    protected function getOrderId(array $commandSubject)
    {
        $paymentDO = $commandSubject['payment'] ?? null;

        if (!$paymentDO instanceof PaymentDataObjectInterface) {
            return null;
        }

        $orderId = $paymentDO->getOrder()->getId();

        return empty($orderId) ? null : $orderId;
    }

    /**
     * Process Errors.
     *
     * @param ResultInterface $result
     */
    protected function processErrors(ResultInterface $result)
    {
        $messages = [];
        $errorsSource = array_merge($result->getErrorCodes(), $result->getFailsDescription());
        foreach ($errorsSource as $errorCodeOrMessage) {
            $errorCodeOrMessage = (string) $errorCodeOrMessage;
            if ($this->errorMessageMapper !== null) {
                $mapped = (string) $this->errorMessageMapper->getMessage($errorCodeOrMessage);
                if (!empty($mapped)) {
                    $messages[] = $mapped;
                    $errorCodeOrMessage = $mapped;
                }
            }
            $this->logger->critical('Payment Error: '.$errorCodeOrMessage);
        }

        throw new CommandException(
            !empty($messages)
                ? __(implode(PHP_EOL, $messages))
                : __('Transaction has been declined. Please try again later.')
        );
    }
}
