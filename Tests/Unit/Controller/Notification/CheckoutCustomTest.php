<?php

namespace Tests\Unit\Controller\Notification;

use Exception;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction;
use MercadoPago\AdbPayment\Controller\Notification\CheckoutCustom;
use MercadoPago\AdbPayment\Model\Notification\InvalidNotificationException;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Controller\NotificationControllerTrait;
use PHPUnit\Framework\TestCase;
use TypeError;

class CheckoutCustomTest extends TestCase
{
    use NotificationControllerTrait;

    public function testRefusesRequestsThatAreNotPost()
    {
        $controller = $this->buildController(CheckoutCustom::class, '', false);

        $controller->execute();

        $this->assertSame(404, $this->resultCode);
    }

    /**
     * Issue #5: the notification without notification_id used to fail with "Undefined index" (HTTP 500).
     */
    public function testRefusesNotificationWithoutNotificationIdWithoutCallingTheApi()
    {
        $controller = $this->buildController(
            CheckoutCustom::class,
            '{"transaction_id":"123","payments_metadata":{"store_id":"1"}}'
        );
        $this->mpApiNotification->expects($this->never())->method('get');

        $controller->execute();

        $this->assertSame(400, $this->resultCode);
        $this->assertSame(400, $this->resultData['error']);
        $this->assertSame('The notification_id field is required.', (string) $this->resultData['message']);
    }

    /**
     * Issue #5: notification_id null used to reach Notification::get(string) and answer 200 with a TypeError.
     *
     * @dataProvider missingNotificationIdProvider
     */
    public function testRefusesMissingNotificationId($body)
    {
        $controller = $this->buildController(CheckoutCustom::class, $body);
        $this->mpApiNotification->expects($this->never())->method('get');

        $controller->execute();

        $this->assertSame(400, $this->resultCode);
        $this->assertSame('The notification_id field is required.', (string) $this->resultData['message']);
        $this->assertSame(
            ['action' => 'notification_error', 'code' => 400, 'reason' => 'missing_notification_id'],
            end($this->logged)
        );
    }

    public function missingNotificationIdProvider()
    {
        return [
            'absent'       => ['{"transaction_id":"123"}'],
            'null'         => ['{"notification_id":null,"transaction_id":"123"}'],
            'empty string' => ['{"notification_id":"","transaction_id":"123"}'],
            'blank string' => ['{"notification_id":"  ","transaction_id":"123"}'],
        ];
    }

    /**
     * Review #42: an id outside the whitelist has its own message and log reason, so a new id format
     * sent by Mercado Pago can be told apart from a notification without id. Only the type and the
     * length of the value are logged.
     *
     * @dataProvider invalidNotificationIdProvider
     */
    public function testRefusesInvalidNotificationId($body, $type, $length)
    {
        $controller = $this->buildController(CheckoutCustom::class, $body);
        $this->mpApiNotification->expects($this->never())->method('get');

        $controller->execute();

        $this->assertSame(400, $this->resultCode);
        $this->assertSame(400, $this->resultData['error']);
        $this->assertSame(
            'The notification_id field has an invalid format.',
            (string) $this->resultData['message']
        );
        $this->assertSame(
            [
                'action'                 => 'notification_error',
                'code'                   => 400,
                'reason'                 => 'invalid_notification_id',
                'notification_id_type'   => $type,
                'notification_id_length' => $length,
            ],
            end($this->logged)
        );
    }

    public function invalidNotificationIdProvider()
    {
        return [
            'array'          => ['{"notification_id":["1"],"transaction_id":"123"}', 'array', null],
            'boolean'        => ['{"notification_id":true}', 'boolean', null],
            'float'          => ['{"notification_id":1.5}', 'double', null],
            'zero'           => ['{"notification_id":0}', 'integer', null],
            'negative'       => ['{"notification_id":-1}', 'integer', null],
            // Review #42: the id goes into the authenticated API path.
            'path traversal' => ['{"notification_id":"../../users/me"}', 'string', 14],
            'query string'   => ['{"notification_id":"P-1?access_token=x"}', 'string', 18],
            'fragment'       => ['{"notification_id":"P-1#x"}', 'string', 5],
            'encoded slash'  => ['{"notification_id":"P-1%2F..%2Fusers"}', 'string', 16],
            'too long'       => ['{"notification_id":"' . str_repeat('9', 65) . '"}', 'string', 65],
        ];
    }

    public function testDoesNotLogTheValueOfAnInvalidNotificationId()
    {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1?secret-marker"}');

        $controller->execute();

        $this->assertSame(400, $this->resultCode);
        $this->assertLogDoesNotContain('secret-marker');
    }

    /**
     * @dataProvider validNotificationIdProvider
     */
    public function testAcceptsTheNotificationIdFormatsOfMercadoPago($body, $expectedId)
    {
        $controller = $this->buildController(CheckoutCustom::class, $body);
        $this->mpApiNotification->expects($this->once())
            ->method('get')
            ->with($expectedId, '1')
            ->willThrowException(new Exception('stop'));

        $controller->execute();
    }

    public function validNotificationIdProvider()
    {
        return [
            'payment'      => ['{"notification_id":"P-123456789012"}', 'P-123456789012'],
            'two payments' => ['{"notification_id":"TP-123456789012"}', 'TP-123456789012'],
            'integer'      => ['{"notification_id":123456}', '123456'],
            'max length'   => ['{"notification_id":"' . str_repeat('9', 64) . '"}', str_repeat('9', 64)],
        ];
    }

    /**
     * @dataProvider invalidPayloadProvider
     */
    public function testRefusesPayloadThatIsNotAJsonObject($body)
    {
        $controller = $this->buildController(CheckoutCustom::class, $body);
        $this->mpApiNotification->expects($this->never())->method('get');

        $controller->execute();

        $this->assertSame(400, $this->resultCode);
        $this->assertSame('The notification payload is not valid JSON.', (string) $this->resultData['message']);
    }

    public function invalidPayloadProvider()
    {
        return [
            'not json'    => ['notification_id=1'],
            'empty body'  => [''],
            'json string' => ['"P-1"'],
        ];
    }

    public function testReadsTheNotificationWithTheStoreOfThePaymentMetadata()
    {
        $controller = $this->buildController(
            CheckoutCustom::class,
            '{"notification_id":"P-1","payments_metadata":{"store_id":2}}'
        );
        $this->mpApiNotification->expects($this->once())
            ->method('get')
            ->with('P-1', '2')
            ->willThrowException(new Exception('stop'));

        $controller->execute();
    }

    public function testUsesTheDefaultStoreWhenTheMetadataStoreIsInvalid()
    {
        $controller = $this->buildController(
            CheckoutCustom::class,
            '{"notification_id":42,"payments_metadata":{"store_id":["2"]}}'
        );
        $this->mpApiNotification->expects($this->once())
            ->method('get')
            ->with('42', '1')
            ->willThrowException(new Exception('stop'));

        $controller->execute();
    }

    public function testAnswers500WithoutInternalDetailsWhenTheApiFails()
    {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')
            ->willThrowException(new Exception('Invalid request to asgard notification: secret body'));

        $controller->execute();

        $this->assertSame(500, $this->resultCode);
        $this->assertSame('Failed to process the notification.', $this->resultData['message']);
        $this->assertSame(
            [
                'action'          => 'notification_error',
                'code'            => 500,
                'reason'          => 'processing_failed',
                'exception_class' => Exception::class,
            ],
            end($this->logged)
        );
        $this->assertLogDoesNotContain('secret body');
    }

    /**
     * Review #42: the raw notification body must not be written to the log, only the validated id.
     */
    public function testDoesNotLogTheRawNotificationBody()
    {
        $controller = $this->buildController(
            CheckoutCustom::class,
            '{"notification_id":"P-1","payer":{"email":"buyer@example.com"}}'
        );
        $this->mpApiNotification->method('get')->willThrowException(new Exception('stop'));

        $controller->execute();

        $this->assertLogDoesNotContain('buyer@example.com');
        $this->assertSame(['action' => 'notification_received', 'notification_id' => 'P-1'], $this->logged[0]);
    }

    public function testDoesNotLogAnInvalidBody()
    {
        $controller = $this->buildController(CheckoutCustom::class, 'raw-secret-body');

        $controller->execute();

        $this->assertSame(400, $this->resultCode);
        $this->assertLogDoesNotContain('raw-secret-body');
        $this->assertSame(
            ['action' => 'notification_error', 'code' => 400, 'reason' => 'invalid_payload'],
            end($this->logged)
        );
    }

    /**
     * Review #42: a failed transaction lookup answered 500 with the original exception message.
     */
    public function testAnswersAGeneric500WhenTheTransactionLookupFails()
    {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));
        $this->transactionRepository->method('getList')
            ->willThrowException(new Exception('SQLSTATE[HY000]: internal database detail'));

        $controller->execute();

        $this->assertSame(500, $this->resultCode);
        $this->assertSame(['error' => 500, 'message' => 'Failed to process the notification.'], $this->resultData);
        $this->assertLogDoesNotContain('SQLSTATE');
    }

    /**
     * A TypeError is not an Exception: it must still end in an error response, never in 200.
     */
    public function testAnswers500OnTypeError()
    {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willThrowException(new TypeError('type error'));

        $controller->execute();

        $this->assertSame(500, $this->resultCode);
        $this->assertSame(
            [
                'action'          => 'notification_error',
                'code'            => 500,
                'reason'          => 'php_error',
                'exception_class' => TypeError::class,
            ],
            end($this->logged)
        );
        $this->assertLogDoesNotContain('type error');
    }

    public function testAnswers500WhenTheNotificationDataIsIncomplete()
    {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn([]);

        $controller->execute();

        $this->assertSame(500, $this->resultCode);
    }

    public function testProcessesAnApprovedNotification()
    {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));

        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getTxnType')->willReturn('authorization');
        $transaction->method('getOrderId')->willReturn(10);
        $this->willFindTransactions([$transaction]);

        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(10);
        $order->method('getState')->willReturn(Order::STATE_PROCESSING);
        $this->orderRepository->method('get')->with(10)->willReturn($order);

        $updatedOrder = $this->createMock(Order::class);
        $updatedOrder->method('getIncrementId')->willReturn('000000010');
        $this->fetchStatus->expects($this->once())->method('fetchFromNotification')->with(10, 'P-1')->willReturn($updatedOrder);

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
    }

    /**
     * Review #42: the 412 of filterInvalidNotification for a closed order has an array message, which
     * strcmp() could not compare (warning, then 500 and a resend). It is answered as the flow intended.
     */
    public function testAnswersTheClosedOrderResultForAnApprovedNotificationOfAClosedOrder()
    {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));

        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getOrderId')->willReturn(10);
        $this->willFindTransactions([$transaction]);

        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(10);
        $order->method('getState')->willReturn(Order::STATE_CLOSED);
        $this->orderRepository->method('get')->willReturn($order);
        $this->fetchStatus->expects($this->never())->method('fetchFromNotification');

        $controller->execute();

        $this->assertSame(412, $this->resultCode);
        $this->assertSame(412, $this->resultData[0]['error']);
        $this->assertSame('Unavailable.', (string) $this->resultData[0]['message']);
        $this->assertSame(Order::STATE_CLOSED, $this->resultData[0]['state']);
    }

    public function testRefusesANotificationWhoseOrderIsNotFound()
    {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));

        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getOrderId')->willReturn(10);
        $this->willFindTransactions([$transaction]);

        $this->orderRepository->method('get')->willReturn($this->createMock(Order::class));

        $controller->execute();

        $this->assertSame(406, $this->resultCode);
    }

    public function testAnswers500WhenTheTransactionLookupFails()
    {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));
        $this->transactionRepository->method('getList')->willThrowException(new Exception('db down'));

        $controller->execute();

        $this->assertSame(500, $this->resultCode);
    }

    /**
     * Review #42: an InputException raised by internal code (API call, transaction lookup or
     * processing) is not a payload error. It answers the generic 500, so Mercado Pago sends the
     * notification again, and its message reaches neither the response nor the log.
     *
     * @dataProvider internalFailureStageProvider
     */
    public function testAnswersAGeneric500ForAnInternalInputException($stage)
    {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->failAt($stage, new InputException(new Phrase('internal detail of %1', [$stage])));

        $controller->execute();

        $this->assertInternalFailureAnswer();
    }

    /**
     * Review #42: the 400 comes from where the payload is validated, not from the exception class. Even
     * the validation exception, if raised after the validation, answers the generic 500.
     *
     * @dataProvider internalFailureStageProvider
     */
    public function testAnswersAGeneric500ForAValidationExceptionRaisedAfterTheValidation($stage)
    {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->failAt(
            $stage,
            new InvalidNotificationException(
                new Phrase('internal detail of %1', [$stage]),
                InvalidNotificationException::REASON_MISSING_NOTIFICATION_ID
            )
        );

        $controller->execute();

        $this->assertInternalFailureAnswer();
    }

    public function internalFailureStageProvider()
    {
        return [
            'api call'           => ['api'],
            'transaction lookup' => ['transaction_lookup'],
            'processing'         => ['processing'],
        ];
    }

    /**
     * Review #42 (P2): the API answered the notification, but the payment update timed out. FetchStatus
     * used to print the failure and the webhook answered 200, so the order stayed new and Mercado Pago
     * did not send the notification again. Now the webhook answers the generic 500 and the order is not
     * saved (no partial write).
     */
    public function testAnswers500WhenThePaymentUpdateFails()
    {
        $fetchedOrder = $this->orderFetchedByARealFetchStatus(new Exception('Read timed out'));
        $fetchedOrder->expects($this->never())->method('save');
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));
        $this->orderToProcess();

        $controller->execute();

        $this->assertInternalFailureAnswer();
        $this->assertLogDoesNotContain('Read timed out');
    }

    /**
     * Review #42 (P2): the control case, with the same real FetchStatus: the update succeeds, the order
     * is saved once and the webhook answers 200.
     */
    public function testAnswers200WhenThePaymentUpdateSucceeds()
    {
        $fetchedOrder = $this->orderFetchedByARealFetchStatus();
        $fetchedOrder->expects($this->once())->method('save');
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));
        $this->orderToProcess();

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(['empty' => null], $this->resultData);
    }

    /**
     * Review #42 (P2): the credit memo of a refund made directly in Mercado Pago fails. The webhook answers
     * 500 (it used to answer 200, so the refund was never completed), the admin is notified and the refund
     * transaction written before it is rolled back with it. The resend creates the refund once.
     */
    public function testAFailedCreditMemoAnswers500AndTheResendCompletesTheRefundOnce()
    {
        $this->creditMemoFailures = 1;

        $this->receiveRefund(CheckoutCustom::class, 'R-1', 10, [], $this->once(), false);

        $this->assertInternalFailureAnswer();
        $this->assertSame([], $this->refundTransactionIds(), 'The refund transaction is rolled back.');
        $this->assertSame([], $this->creditMemos);

        $this->receiveRefund(CheckoutCustom::class, 'R-1', 10, [], $this->once());

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(['R-1'], $this->refundTransactionIds());
        $this->assertCount(1, $this->creditMemos);
        $this->assertSame('R-1', $this->creditMemos[0]->getTransactionId());
    }

    /**
     * Review #42 (P2): the partial write of an earlier version (the refund transaction saved, the credit memo
     * not): the resend creates only the credit memo, without a second refund transaction.
     */
    public function testAPartialWriteOfAnEarlierVersionCreatesOnlyTheCreditMemo()
    {
        $this->refundTransactions = [[Transaction::TYPE_REFUND, 'R-1']];

        $this->receiveRefund(CheckoutCustom::class, 'R-1', 10);

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(['R-1'], $this->refundTransactionIds());
        $this->assertCount(1, $this->creditMemos);
        $this->assertSame(0, $this->orderSaves, 'No refund transaction is added, so the order is not saved for it.');
    }

    /**
     * Review #42 (klucena_meli and the Code Reviewer): two overlapping deliveries of the same refund both pass
     * the first check (no credit memo yet). The order lock serializes them: when the second one gets the lock,
     * the first has committed its credit memo, which the second reads again inside the lock, so it creates
     * nothing.
     */
    public function testTwoOverlappingDeliveriesOfTheSameRefundCreateOneCreditMemo()
    {
        $this->onOrderLock = function () {
            // The first delivery, which held the lock, finished: credit memo, transaction and payment update.
            $this->refundTransactions[] = [Transaction::TYPE_REFUND, 'R-1'];
            $this->creditMemos[] = $this->creditMemoOf('R-1');
            $this->refundUpdated['R-1'] = true;
        };

        $this->receiveRefund(CheckoutCustom::class, 'R-1', 10, [], $this->never(), false);

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(1, $this->orderLocks);
        $this->assertCount(1, $this->creditMemos);
        $this->assertSame(['R-1'], $this->refundTransactionIds());
    }

    /**
     * Review #42 (klucena_meli): the credit memo is saved, then the payment update that follows it fails (500).
     * The resend finds the credit memo and resumes only the pending update; the next resend writes nothing.
     */
    public function testAFailedPaymentUpdateAfterTheCreditMemoIsResumedOnTheResend()
    {
        $this->receiveRefund(CheckoutCustom::class, 'R-1', 10, [], $this->once(), true, new Exception('Read timed out'));

        $this->assertInternalFailureAnswer();
        $this->assertCount(1, $this->creditMemos);
        $this->assertArrayNotHasKey('R-1', $this->refundUpdated);

        $this->receiveRefund(CheckoutCustom::class, 'R-1', 10, [], $this->never());

        $this->assertSame(200, $this->resultCode);
        $this->assertCount(1, $this->creditMemos, 'The credit memo is kept and not created again.');
        $this->assertTrue($this->refundUpdated['R-1']);

        $saves = $this->transactionSaves;
        $this->receiveRefund(CheckoutCustom::class, 'R-1', 10, [], $this->never(), false);

        $this->assertSame(200, $this->resultCode);
        $this->assertSame($saves, $this->transactionSaves);
    }

    /**
     * Review #42 (P2): the resend of a refund already completed (its credit memo is in Magento) answers 200
     * and writes nothing: no credit memo, no transaction, no order save, no admin notification and no
     * payment update.
     */
    public function testTheResendOfACompletedRefundWritesNothing()
    {
        $this->receiveRefund(CheckoutCustom::class, 'R-1', 10);
        $this->assertCount(1, $this->creditMemos);
        $saves = $this->orderSaves;

        $this->receiveRefund(CheckoutCustom::class, 'R-1', 10, [], $this->never(), false);

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(['empty' => null], $this->resultData);
        $this->assertCount(1, $this->creditMemos);
        $this->assertSame(['R-1'], $this->refundTransactionIds());
        $this->assertSame($saves, $this->orderSaves);
    }

    /**
     * Review #42 (P2): two partial refunds of the same order are two Mercado Pago refunds, so two credit
     * memos; the resend of the second one does not add a third.
     */
    public function testTwoDistinctPartialRefundsCreateTwoCreditMemos()
    {
        $this->receiveRefund(CheckoutCustom::class, 'R-1', 10);
        $this->receiveRefund(CheckoutCustom::class, 'R-2', 20, ['R-1' => 10]);
        $this->receiveRefund(CheckoutCustom::class, 'R-2', 20, ['R-1' => 10], $this->never(), false);

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(['R-1', 'R-2'], $this->refundTransactionIds());
        $this->assertSame(
            ['R-1', 'R-2'],
            array_map(
                function ($creditMemo) {
                    return $creditMemo->getTransactionId();
                },
                $this->creditMemos
            )
        );
    }

    /**
     * Review #42 (skhalil_meli): a cancelled or rejected notification for an order already canceled (by the
     * cron, the admin or an earlier notification). The payment update fails in Order::registerCancellation()
     * ("We cannot cancel this order."), which the webhook now throws, so every resend answered 500. The
     * order is already in the final state of the payment: 200, without updating nor saving it.
     *
     * @dataProvider terminalNegativeStatusProvider
     */
    public function testATerminalNegativeNotificationForACanceledOrderAnswers200WithoutWriting($status)
    {
        $fetchedOrder = $this->orderFetchedByARealFetchStatus(
            new LocalizedException(new Phrase('We cannot cancel this order.')),
            false
        );
        $fetchedOrder->expects($this->never())->method('save');
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData($status));
        $this->orderToProcess(Order::STATE_CANCELED);

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(['empty' => null], $this->resultData);
    }

    public function terminalNegativeStatusProvider()
    {
        return [
            'cancelled' => ['cancelled'],
            'rejected'  => ['rejected'],
        ];
    }

    /**
     * The control case: a cancelled notification for an order that is not canceled yet still updates the
     * payment (which cancels the order) and saves the order.
     */
    public function testACancelledNotificationOfAnOpenOrderStillUpdatesThePayment()
    {
        $fetchedOrder = $this->orderFetchedByARealFetchStatus();
        $fetchedOrder->expects($this->once())->method('save');
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('cancelled'));
        $this->orderToProcess();

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
    }

    public function testAcknowledgesARefundOfAnOrderAlreadyClosed()
    {
        $data = $this->notificationData('refunded');
        $data['payments_details'] = [['refunds' => ['R-1' => ['metadata' => []]]]];
        $data['refunds_notifying'] = [['id' => 'R-1', 'notifying' => true, 'amount' => 10]];

        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($data);

        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getOrderId')->willReturn(10);
        $this->willFindTransactions([$transaction]);

        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(10);
        $order->method('getState')->willReturn(Order::STATE_CLOSED);
        $this->orderRepository->method('get')->willReturn($order);
        $this->notifier->expects($this->once())->method('addCritical');
        $this->fetchStatus->method('fetchFromNotification')->willReturn($order);

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
    }

    /**
     * PSW-5150: a resend of the same Pix notification (same status, same payments) ran the payment update
     * again, which only added "There is no update for the payment." to the order history. It answers 200
     * without updating nor saving the order.
     *
     * @dataProvider alreadyAppliedProvider
     */
    public function testTheResendOfANotificationAlreadyAppliedWritesNothing($status, $statusDetail, $state, $orderStatus)
    {
        $data = $this->pixNotification($status, $statusDetail);
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-194337529306"}');
        $this->mpApiNotification->method('get')->willReturn($data);
        $order = $this->orderToProcess($state, $orderStatus, $this->paymentAppliedFrom($data));
        $order->expects($this->never())->method('save');
        $order->expects($this->never())->method('addStatusHistoryComment');
        $this->fetchStatus->expects($this->never())->method('fetchFromNotification');

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(['empty' => null], $this->resultData);
    }

    public function alreadyAppliedProvider()
    {
        return [
            'approved' => ['approved', 'accredited', Order::STATE_PROCESSING, Order::STATE_PROCESSING],
            'pending'  => ['pending', 'pending_waiting_transfer', Order::STATE_NEW, 'pending'],
        ];
    }

    /**
     * PSW-5150: anything that the order does not have yet is still applied by the payment update.
     *
     * @dataProvider notAppliedYetProvider
     */
    public function testANotificationThatChangesThePaymentIsStillApplied(
        array $saved,
        array $notified,
        $state,
        $orderStatus
    ) {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-194337529306"}');
        $this->mpApiNotification->method('get')->willReturn($notified);
        $order = $this->orderToProcess($state, $orderStatus, $this->paymentAppliedFrom($saved));
        $this->fetchStatus->expects($this->once())->method('fetchFromNotification')
            ->with(10, 'P-194337529306')->willReturn($order);

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
    }

    public function notAppliedYetProvider()
    {
        $pending = $this->pixNotification('pending', 'pending_waiting_transfer');
        $approved = $this->pixNotification('approved', 'accredited');
        $otherDetail = $this->pixNotification('approved', 'accredited');
        $otherDetail['payments_details'][0]['paid_amount'] = 100.0;
        $twoPayments = $approved;
        $twoPayments['payments_details'] = $this->notifiedPayments('approved', 'accredited', ['1', '2']);

        return [
            'pending, then approved'            => [$pending, $approved, Order::STATE_NEW, 'pending'],
            'approved, order not captured yet'  => [$approved, $approved, Order::STATE_NEW, 'pending'],
            'approved, order in payment review' => [$approved, $approved, Order::STATE_PAYMENT_REVIEW, 'payment_review'],
            'another paid amount'               => [$approved, $otherDetail, Order::STATE_PROCESSING, 'processing'],
            'another payment'                   => [$approved, $twoPayments, Order::STATE_PROCESSING, 'processing'],
        ];
    }

    /**
     * PSW-5150: the payment saved before the update (Pix: status pending from the order creation, no
     * payments yet) is updated by the first notification.
     */
    public function testTheFirstNotificationOfAPaymentIsApplied()
    {
        $data = $this->pixNotification('approved', 'accredited');
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-194337529306"}');
        $this->mpApiNotification->method('get')->willReturn($data);
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            function ($key = null) {
                return $key === 'mp_status' ? 'pending' : null;
            }
        );
        $order = $this->orderToProcess(Order::STATE_NEW, 'pending', $payment);
        $this->fetchStatus->expects($this->once())->method('fetchFromNotification')->willReturn($order);

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
    }

    /**
     * PSW-5150: an approved card payment is found by its capture transaction, which was skipped without
     * looking at the order: a closed order answered 200. It answers the 412 of the other methods, with the
     * same body, before any write.
     */
    public function testAnApprovedCardNotificationOfAClosedOrderAnswers412()
    {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-193208633073"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));
        $order = $this->orderToProcess(Order::STATE_CLOSED, Order::STATE_CLOSED, null, 'capture');
        $order->expects($this->never())->method('save');
        $this->fetchStatus->expects($this->never())->method('fetchFromNotification');

        $controller->execute();

        $this->assertSame(412, $this->resultCode);
        $this->assertSame(
            [['error' => 412, 'message' => 'Unavailable.', 'state' => Order::STATE_CLOSED]],
            $this->renderedResultData()
        );
    }

    /**
     * PSW-5150: the 412 of a closed order is the same for the card (capture transaction) and for Pix
     * (authorization transaction).
     */
    public function testTheClosedOrderAnswerIsTheSameForCardAndPix()
    {
        $answers = [];

        foreach (['capture', 'authorization'] as $txnType) {
            $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
            $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));
            $this->orderToProcess(Order::STATE_CLOSED, Order::STATE_CLOSED, null, $txnType);
            $this->fetchStatus->expects($this->never())->method('fetchFromNotification');

            $controller->execute();

            $answers[$txnType] = [$this->resultCode, $this->renderedResultData()];
        }

        $this->assertSame($answers['authorization'], $answers['capture']);
        $this->assertSame(412, $answers['capture'][0]);
    }

    /**
     * The control case: an approved card payment of an open order still has nothing to update (200).
     */
    public function testAnApprovedCardNotificationOfAnOpenOrderAnswers200WithoutWriting()
    {
        $controller = $this->buildController(CheckoutCustom::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));
        $order = $this->orderToProcess(Order::STATE_PROCESSING, Order::STATE_PROCESSING, null, 'capture');
        $order->expects($this->never())->method('save');
        $this->fetchStatus->expects($this->never())->method('fetchFromNotification');

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(['empty' => null], $this->resultData);
    }

    /**
     * An authorization transaction of order 10, in state new, found by the notification.
     *
     * @param string       $state
     * @param string|null  $status
     * @param Payment|null $payment
     * @param string       $txnType
     *
     * @return Order|\PHPUnit\Framework\MockObject\MockObject
     */
    private function orderToProcess($state = Order::STATE_NEW, $status = null, $payment = null, $txnType = 'authorization')
    {
        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getTxnType')->willReturn($txnType);
        $transaction->method('getOrderId')->willReturn(10);
        $this->willFindTransactions([$transaction]);

        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(10);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getIncrementId')->willReturn('000000010');
        $order->method('getState')->willReturn($state);
        $order->method('getStatus')->willReturn($status);
        if ($payment) {
            $order->method('getPayment')->willReturn($payment);
        }
        $this->orderRepository->method('get')->with(10)->willReturn($order);

        return $order;
    }

    /**
     * The result data with its phrases rendered.
     *
     * @return mixed
     */
    private function renderedResultData()
    {
        return json_decode(json_encode($this->resultData), true);
    }

    /**
     * A Pix notification, as the Mercado Pago API returns it.
     *
     * @param string $status
     * @param string $statusDetail
     *
     * @return array
     */
    private function pixNotification($status, $statusDetail)
    {
        return [
            'transaction_id'   => '194337529306',
            'status'           => $status,
            'notification_id'  => 'P-194337529306',
            'payments_details' => $this->notifiedPayments($status, $statusDetail),
        ];
    }

    /**
     * Receive a refund notification of order 10 (state new, refund applied in the store), with the refund
     * data of simulateRefunds() kept between calls.
     *
     * @param string                                              $controllerClass
     * @param string                                              $refundId        The refund being notified.
     * @param float                                               $amount
     * @param array                                               $previous        Earlier refunds of the payment, id => amount.
     * @param \PHPUnit\Framework\MockObject\Rule\InvocationOrder|null $notified       Admin notifications.
     * @param bool                                                $fetchesStatus   Whether the payment is updated.
     * @param Exception|null                                      $fetchFailure    Failure of that update.
     *
     * @return void
     */
    private function receiveRefund(
        $controllerClass,
        $refundId,
        $amount,
        array $previous = [],
        $notified = null,
        $fetchesStatus = true,
        $fetchFailure = null
    ) {
        $data = $this->notificationData('refunded');
        $refunds = [];
        $notifying = [];
        foreach ($previous as $id => $value) {
            $refunds[$id] = ['metadata' => []];
            $notifying[] = ['id' => $id, 'notifying' => false, 'amount' => $value];
        }
        $refunds[$refundId] = ['metadata' => []];
        $notifying[] = ['id' => $refundId, 'notifying' => true, 'amount' => $amount];
        $data['payments_details'] = [['refunds' => $refunds]];
        $data['refunds_notifying'] = $notifying;

        $controller = $this->buildController($controllerClass, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($data);
        $order = $this->orderToProcess();
        $this->config->method('isApplyRefund')->willReturn(true);
        $this->simulateRefunds($order);
        $this->notifier->expects($notified ?: $this->once())->method('addCritical');
        $fetch = $this->fetchStatus->expects($fetchesStatus ? $this->once() : $this->never())
            ->method('fetchFromNotification');
        $fetchFailure ? $fetch->willThrowException($fetchFailure) : $fetch->willReturn($order);

        $controller->execute();
    }

    /**
     * Make the notification fail at the given stage, after the payload validation.
     *
     * @param string    $stage
     * @param Exception $exc
     *
     * @return void
     */
    private function failAt($stage, Exception $exc)
    {
        if ($stage === 'api') {
            $this->mpApiNotification->method('get')->willThrowException($exc);

            return;
        }

        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));

        if ($stage === 'transaction_lookup') {
            $this->transactionRepository->method('getList')->willThrowException($exc);

            return;
        }

        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getTxnType')->willReturn('authorization');
        $transaction->method('getOrderId')->willReturn(10);
        $this->willFindTransactions([$transaction]);

        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(10);
        $order->method('getState')->willReturn(Order::STATE_PROCESSING);
        $this->orderRepository->method('get')->with(10)->willReturn($order);
        $this->fetchStatus->expects($this->once())->method('fetchFromNotification')->willThrowException($exc);
    }

    /**
     * @return void
     */
    private function assertInternalFailureAnswer()
    {
        $this->assertSame(500, $this->resultCode);
        $this->assertSame(['error' => 500, 'message' => 'Failed to process the notification.'], $this->resultData);
        $entry = end($this->logged);
        // PSW-5146: the class of the exception goes to the log, never its message.
        $this->assertSame(
            ['action' => 'notification_error', 'code' => 500, 'reason' => 'processing_failed'],
            array_diff_key($entry, ['exception_class' => true])
        );
        $this->assertTrue(class_exists($entry['exception_class']));
        $this->assertLogDoesNotContain('internal detail');
    }

    /**
     * @param string $status
     *
     * @return array
     */
    private function notificationData($status)
    {
        return [
            'transaction_id'   => 'T-1',
            'status'           => $status,
            'notification_id'  => 'P-1',
            'payments_details' => [],
        ];
    }
}
