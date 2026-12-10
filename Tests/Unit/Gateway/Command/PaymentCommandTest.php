<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Gateway\Command;

use Exception;
use Magento\Payment\Gateway\Command\CommandPoolInterface;
use Magento\Payment\Gateway\Data\OrderAdapterInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Gateway\Http\ClientInterface;
use Magento\Payment\Gateway\Http\TransferFactoryInterface;
use Magento\Payment\Gateway\Http\TransferInterface;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Payment\Gateway\Response\HandlerInterface;
use MercadoPago\AdbPayment\Gateway\Command\PaymentCommand;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TypeError;

/**
 * PSW-5145: a failure while handling the response of a created payment rolls the order back, and the payment
 * stays at Mercado Pago without an order. The failure is logged with the payment id and a controlled reason.
 */
class PaymentCommandTest extends TestCase
{
    private const RESPONSE = [
        'id' => 1000000001,
        'status' => 'pending',
        'payment_method_id' => 'bolbradesco',
        'payer' => ['email' => 'buyer@example.com'],
    ];

    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;

    /**
     * @var HandlerInterface|MockObject
     */
    private $handler;

    public function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->handler = $this->createMock(HandlerInterface::class);
    }

    private function command(): PaymentCommand
    {
        $transferFactory = $this->createMock(TransferFactoryInterface::class);
        $transferFactory->method('create')->willReturn($this->createMock(TransferInterface::class));
        $client = $this->createMock(ClientInterface::class);
        $client->method('placeRequest')->willReturn(self::RESPONSE);

        $requestBuilder = $this->createMock(BuilderInterface::class);
        $requestBuilder->method('build')->willReturn([]);

        return new PaymentCommand(
            $this->createMock(CommandPoolInterface::class),
            $requestBuilder,
            $transferFactory,
            $client,
            $this->logger,
            $this->handler
        );
    }

    private function subject($orderId): array
    {
        $order = $this->createMock(OrderAdapterInterface::class);
        $order->method('getId')->willReturn($orderId);
        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getOrder')->willReturn($order);

        return ['payment' => $paymentDO];
    }

    private function expectLog(string $message, string $reason, $orderId, string $exception): void
    {
        $this->logger->expects($this->once())
            ->method('critical')
            ->with(
                $message,
                $this->callback(function (array $context) use ($reason, $orderId, $exception) {
                    $this->assertSame(
                        [
                            'reason' => $reason,
                            'order_id' => $orderId,
                            'mp_payment_id' => 1000000001,
                            'mp_status' => 'pending',
                            'payment_method_id' => 'bolbradesco',
                            'exception' => $exception,
                            'file' => 'PaymentCommandTest.php',
                        ],
                        array_diff_key($context, ['line' => true])
                    );
                    $this->assertIsInt($context['line']);
                    $this->assertStringNotContainsString('buyer@example.com', json_encode($context));
                    $this->assertStringNotContainsString('secret detail', json_encode($context));

                    return true;
                })
            );
    }

    public function testFailureBeforeTheOrderIsSavedLogsThePaymentWithoutOrderAndRethrows(): void
    {
        $failure = new Exception('Notice: Undefined index: financial_institution, secret detail');
        $this->handler->method('handle')->willThrowException($failure);
        $this->expectLog(
            'MercadoPago: payment created at Mercado Pago without an order',
            PaymentCommand::ORPHAN_PAYMENT_REASON,
            null,
            Exception::class
        );

        try {
            $this->command()->execute($this->subject(null));
            $this->fail('The failure of the handler must reach the checkout.');
        } catch (Exception $exc) {
            $this->assertSame($failure, $exc);
        }
    }

    public function testPhpErrorOfTheHandlerIsAlsoLogged(): void
    {
        $this->handler->method('handle')->willThrowException(new TypeError('secret detail'));
        $this->expectLog(
            'MercadoPago: payment created at Mercado Pago without an order',
            PaymentCommand::ORPHAN_PAYMENT_REASON,
            null,
            TypeError::class
        );
        $this->expectException(TypeError::class);

        $this->command()->execute($this->subject(''));
    }

    public function testFailureOfAnExistingOrderLogsTheHandlerFailure(): void
    {
        $this->handler->method('handle')->willThrowException(new Exception('secret detail'));
        $this->expectLog(
            'MercadoPago: the response of Mercado Pago could not be handled',
            PaymentCommand::HANDLER_FAILED_REASON,
            42,
            Exception::class
        );
        $this->expectException(Exception::class);

        $this->command()->execute($this->subject(42));
    }

    public function testSubjectWithoutPaymentIsLoggedAsWithoutOrder(): void
    {
        $this->handler->method('handle')->willThrowException(new Exception('secret detail'));
        $this->expectLog(
            'MercadoPago: payment created at Mercado Pago without an order',
            PaymentCommand::ORPHAN_PAYMENT_REASON,
            null,
            Exception::class
        );
        $this->expectException(Exception::class);

        $this->command()->execute([]);
    }

    public function testHandledResponseIsNotLogged(): void
    {
        $this->handler->expects($this->once())->method('handle')->with($this->anything(), self::RESPONSE);
        $this->logger->expects($this->never())->method('critical');

        $this->command()->execute($this->subject(null));
    }
}
