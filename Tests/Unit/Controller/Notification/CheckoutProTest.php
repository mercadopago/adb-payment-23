<?php

namespace Tests\Unit\Controller\Notification;

use Exception;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction;
use MercadoPago\AdbPayment\Controller\Notification\CheckoutPro;
use MercadoPago\AdbPayment\Model\Notification\InvalidNotificationException;
use MercadoPago\AdbPayment\Tests\Unit\Mocks\Controller\NotificationControllerTrait;
use PHPUnit\Framework\TestCase;
use TypeError;

class CheckoutProTest extends TestCase
{
    use NotificationControllerTrait;

    public function testRefusesRequestsThatAreNotPost()
    {
        $controller = $this->buildController(CheckoutPro::class, '', false);

        $controller->execute();

        $this->assertSame(404, $this->resultCode);
    }

    /**
     * Issue #5, for Checkout Pro notifications.
     *
     * @dataProvider missingNotificationIdProvider
     */
    public function testRefusesNotificationWithoutNotificationIdWithoutCallingTheApi($body)
    {
        $controller = $this->buildController(CheckoutPro::class, $body);
        $this->mpApiNotification->expects($this->never())->method('get');

        $controller->execute();

        $this->assertSame(400, $this->resultCode);
        $this->assertSame('The notification_id field is required.', (string) $this->resultData['message']);
    }

    public function missingNotificationIdProvider()
    {
        return [
            'absent' => ['{"transaction_id":"123","payments_metadata":{"store_id":"1"}}'],
            'null'   => ['{"notification_id":null,"transaction_id":"123"}'],
        ];
    }

    /**
     * Review #42: an id outside the whitelist is told apart from a missing one.
     */
    public function testRefusesNotificationIdWithInvalidFormat()
    {
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"../../users/me"}');
        $this->mpApiNotification->expects($this->never())->method('get');

        $controller->execute();

        $this->assertSame(400, $this->resultCode);
        $this->assertSame(
            'The notification_id field has an invalid format.',
            (string) $this->resultData['message']
        );
        $this->assertSame('invalid_notification_id', end($this->logged)['reason']);
        $this->assertSame(14, end($this->logged)['notification_id_length']);
    }

    public function testRefusesPayloadThatIsNotJson()
    {
        $controller = $this->buildController(CheckoutPro::class, 'not json');

        $controller->execute();

        $this->assertSame(400, $this->resultCode);
    }

    public function testAnswers500OnTypeError()
    {
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willThrowException(new TypeError('type error'));

        $controller->execute();

        $this->assertSame(500, $this->resultCode);
        $this->assertSame('Failed to process the notification.', $this->resultData['message']);
    }

    public function testAnswers500WhenTheApiFails()
    {
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willThrowException(new Exception('api down'));

        $controller->execute();

        $this->assertSame(500, $this->resultCode);
    }

    public function testAnswers500WhenTheNotificationDataIsIncomplete()
    {
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn(['status' => 'approved']);

        $controller->execute();

        $this->assertSame(500, $this->resultCode);
    }

    public function testIgnoresStatusesThatAreNotProcessed()
    {
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('in_process'));
        $this->transactionRepository->expects($this->never())->method('getList');

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
    }

    /**
     * Review #42: a failed transaction lookup answered 500 with the original exception message.
     */
    public function testAnswersAGeneric500WhenTheTransactionLookupFails()
    {
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));
        $this->transactionRepository->method('getList')
            ->willThrowException(new Exception('SQLSTATE[HY000]: internal database detail'));

        $controller->execute();

        $this->assertSame(500, $this->resultCode);
        $this->assertSame(['error' => 500, 'message' => 'Failed to process the notification.'], $this->resultData);
        $this->assertLogDoesNotContain('SQLSTATE');
    }

    public function testDoesNotLogTheRawNotificationBodyNorTheExceptionMessage()
    {
        $controller = $this->buildController(
            CheckoutPro::class,
            '{"notification_id":"P-1","payer":{"email":"buyer@example.com"}}'
        );
        $this->mpApiNotification->method('get')
            ->willThrowException(new Exception('Invalid request to asgard notification: {"payer":"x"}'));

        $controller->execute();

        $this->assertSame(500, $this->resultCode);
        $this->assertLogDoesNotContain('buyer@example.com');
        $this->assertLogDoesNotContain('asgard');
    }

    public function testProcessesAnApprovedNotification()
    {
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));

        $order = $this->orderFor(Order::STATE_NEW);

        $updatedOrder = $this->createMock(Order::class);
        $updatedOrder->method('getIncrementId')->willReturn('000000010');
        $this->fetchStatus->expects($this->once())->method('fetchFromNotification')->with(10, 'P-1')->willReturn($updatedOrder);

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
    }

    /**
     * Review #42 (P2): the payment update of FetchStatus times out. The webhook used to answer 200 with
     * the order still new; now it answers the generic 500 and the order loaded by FetchStatus is not
     * saved. A resend adds the same child transaction again, which Magento reuses by its txn_id.
     */
    public function testAnswers500WhenThePaymentUpdateFails()
    {
        $fetchedOrder = $this->orderFetchedByARealFetchStatus(new Exception('Read timed out'));
        $fetchedOrder->expects($this->never())->method('save');
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));
        $this->orderFor(Order::STATE_NEW);

        $controller->execute();

        $this->assertInternalFailureAnswer();
        $this->assertLogDoesNotContain('Read timed out');
    }

    /**
     * Review #42 (P2): the control case, with the same real FetchStatus.
     */
    public function testAnswers200WhenThePaymentUpdateSucceeds()
    {
        $fetchedOrder = $this->orderFetchedByARealFetchStatus();
        $fetchedOrder->expects($this->once())->method('save');
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));
        $this->orderFor(Order::STATE_NEW);

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
    }

    /**
     * Review #42 (P2): in Checkout Pro too, a failed credit memo answers 500, and the resend creates only
     * the credit memo, keyed by the Mercado Pago refund id.
     */
    public function testAFailedCreditMemoAnswers500AndTheResendCompletesTheRefundOnce()
    {
        $this->creditMemoFailures = 1;

        $this->receiveRefund('R-1', $this->once(), $this->never());

        $this->assertInternalFailureAnswer();
        $this->assertSame([], $this->refundTransactionIds(), 'The refund transaction is rolled back.');
        $this->assertSame([], $this->creditMemos);

        $this->receiveRefund('R-1', $this->once(), $this->atLeastOnce());

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(['R-1'], $this->refundTransactionIds());
        $this->assertCount(1, $this->creditMemos);
    }

    /**
     * Review #42 (klucena_meli): the credit memo is saved, then the update of the child payments fails (500).
     * The resend finds the credit memo and resumes only the child payments; the next resend writes nothing.
     */
    public function testAFailedChildPaymentUpdateAfterTheCreditMemoIsResumedOnTheResend()
    {
        $this->receiveRefund('R-1', $this->once(), $this->once(), new Exception('Read timed out'));

        $this->assertInternalFailureAnswer();
        $this->assertCount(1, $this->creditMemos);
        $this->assertArrayNotHasKey('R-1', $this->refundUpdated);

        $this->receiveRefund('R-1', $this->never(), $this->once());

        $this->assertSame(200, $this->resultCode);
        $this->assertCount(1, $this->creditMemos);
        $this->assertTrue($this->refundUpdated['R-1']);

        $this->receiveRefund('R-1', $this->never(), $this->never());

        $this->assertSame(200, $this->resultCode);
        $this->assertCount(1, $this->creditMemos);
    }

    /**
     * Review #42 (klucena_meli and the Code Reviewer): two overlapping deliveries of the same refund in
     * Checkout Pro; the second one waits for the order lock and creates nothing.
     */
    public function testTwoOverlappingDeliveriesOfTheSameRefundCreateOneCreditMemo()
    {
        $this->onOrderLock = function () {
            $this->refundTransactions[] = [Transaction::TYPE_REFUND, 'R-1'];
            $this->creditMemos[] = $this->creditMemoOf('R-1');
            $this->refundUpdated['R-1'] = true;
        };

        $this->receiveRefund('R-1', $this->never(), $this->never());

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(1, $this->orderLocks);
        $this->assertCount(1, $this->creditMemos);
    }

    /**
     * Review #42 (P2): the resend of a completed refund answers 200 without the chain that adds the child
     * payments and saves the order again.
     */
    public function testTheResendOfACompletedRefundWritesNothing()
    {
        $this->receiveRefund('R-1', $this->once(), $this->atLeastOnce());
        $saves = $this->orderSaves;

        $this->receiveRefund('R-1', $this->never(), $this->never());

        $this->assertSame(200, $this->resultCode);
        $this->assertCount(1, $this->creditMemos);
        $this->assertSame(['R-1'], $this->refundTransactionIds());
        $this->assertSame($saves, $this->orderSaves);
    }

    /**
     * Review #42 (P2): on the refund paths, Checkout Pro refreshes the child payments through
     * CheckoutProAddChildPayment, which used to print a failed payment update and answer 200. The real
     * class now throws it, so the webhook answers 500 and the order is not saved after the failure.
     */
    public function testAFailedChildPaymentUpdateOnARefundPathAnswers500()
    {
        $childOrder = $this->orderOfARealAddChildPayment(new Exception('Read timed out'));
        $childOrder->expects($this->once())->method('save');
        $data = $this->notificationData('refunded');
        $data['payments_details'] = [['id' => 'C-1', 'refunds' => ['R-1' => ['metadata' => ['origem' => 'magento']]]]];
        $data['refunds_notifying'] = [['id' => 'R-1', 'notifying' => true, 'amount' => 10]];

        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($data);
        $this->orderFor(Order::STATE_NEW);

        $controller->execute();

        $this->assertInternalFailureAnswer();
        $this->assertLogDoesNotContain('Read timed out');
    }

    public function testAnswers200WhenTheChildPaymentUpdateOfARefundPathSucceeds()
    {
        $childOrder = $this->orderOfARealAddChildPayment();
        $childOrder->expects($this->exactly(2))->method('save');
        $data = $this->notificationData('refunded');
        $data['payments_details'] = [['id' => 'C-1', 'refunds' => ['R-1' => ['metadata' => ['origem' => 'magento']]]]];
        $data['refunds_notifying'] = [['id' => 'R-1', 'notifying' => true, 'amount' => 10]];

        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($data);
        $this->orderFor(Order::STATE_NEW);

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
    }

    /**
     * Review #42 (skhalil_meli): in Checkout Pro too, a cancelled notification for an order already canceled
     * (for example by the Checkout Pro cancellation cron) answers 200 without the child transaction, the
     * payment update (which failed in Order::registerCancellation()) nor CheckoutProAddChildPayment.
     */
    public function testACancelledNotificationForACanceledOrderAnswers200WithoutWriting()
    {
        $fetchedOrder = $this->orderFetchedByARealFetchStatus(
            new LocalizedException(new Phrase('We cannot cancel this order.')),
            false
        );
        $fetchedOrder->expects($this->never())->method('save');
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('cancelled'));
        $order = $this->orderFor(Order::STATE_CANCELED);
        $order->getPayment()->expects($this->never())->method('addTransaction');
        $order->expects($this->never())->method('save');
        $this->addChildPayment->expects($this->never())->method('addFromNotification');

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(['empty' => null], $this->resultData);
    }

    /**
     * PSW-5148: an order canceled before the payment deadline (by the admin, or with a preference that could not
     * be expired) can still be paid. The approved notification of that payment is not dropped as an order
     * already canceled: the child payment is added and the payment is read again on Mercado Pago, which records
     * it on the order.
     */
    public function testAnApprovedNotificationForACanceledOrderIsStillFetched()
    {
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));
        $order = $this->orderFor(Order::STATE_CANCELED);
        $order->getPayment()->expects($this->once())->method('addTransaction');

        $updatedOrder = $this->createMock(Order::class);
        $updatedOrder->method('getIncrementId')->willReturn('000000010');
        $updatedOrder->method('getState')->willReturn(Order::STATE_CANCELED);
        $this->fetchStatus->expects($this->once())->method('fetchFromNotification')->with(10, 'P-1')
            ->willReturn($updatedOrder);

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
    }

    public function testAddsTheChildPaymentsOfAPendingNotification()
    {
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('pending'));

        $this->orderFor(Order::STATE_NEW);
        $this->fetchStatus->method('fetchFromNotification')->willReturn($this->createMock(Order::class));
        $this->addChildPayment->expects($this->atLeastOnce())->method('addFromNotification');

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
    }

    public function testDoesNotFetchTheStatusWhenTheOrderIsNotFound()
    {
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));

        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getOrderId')->willReturn(10);
        $this->willFindTransactions([$transaction]);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($this->createMock(Payment::class));
        $this->orderRepository->method('get')->willReturn($order);
        $this->fetchStatus->expects($this->never())->method('fetchFromNotification');

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(['empty' => null], $this->resultData);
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
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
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
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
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
            'child payments'     => ['child_payments'],
        ];
    }

    /**
     * Review #42: the array message of the closed order result is not compared with strcmp(), and the
     * closed order answers 412 without adding child payments nor fetching the status.
     *
     * @dataProvider notRefundStatusProvider
     */
    public function testAnswers412ForAClosedOrderWithoutTouchingThePayment($status)
    {
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($this->notificationData($status));
        $this->orderFor(Order::STATE_CLOSED);
        $this->fetchStatus->expects($this->never())->method('fetchFromNotification');
        $this->addChildPayment->expects($this->never())->method('addFromNotification');

        $controller->execute();

        $this->assertSame(412, $this->resultCode);
        $this->assertSame(412, $this->resultData[0]['error']);
        $this->assertSame('Unavailable.', (string) $this->resultData[0]['message']);
        $this->assertSame(Order::STATE_CLOSED, $this->resultData[0]['state']);
    }

    public function notRefundStatusProvider()
    {
        return [
            'approved' => ['approved'],
            'pending'  => ['pending'],
        ];
    }

    /**
     * PSW-5150: a resend of the same Checkout Pro notification added the child authorization transaction
     * again (reopening it and changing the last_trans_id) and ran the payment update, which added "There
     * is no update for the payment." to the history. With the status and the payments the order already
     * has, and the child transaction saved, it answers 200 without writing.
     *
     * @dataProvider alreadyAppliedProvider
     */
    public function testTheResendOfANotificationAlreadyAppliedWritesNothing($status, $statusDetail, $state, $orderStatus)
    {
        $data = $this->proNotification($status, $statusDetail);
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"M-46842012731"}');
        $this->mpApiNotification->method('get')->willReturn($data);
        $payment = $this->paymentAppliedFrom($data);
        $payment->expects($this->never())->method('addTransaction');
        $payment->expects($this->never())->method('setTransactionId');
        $payment->expects($this->never())->method('setLastTransId');
        $order = $this->proOrder($state, $orderStatus, $payment, true);
        $order->expects($this->never())->method('save');
        $this->fetchStatus->expects($this->never())->method('fetchFromNotification');
        $this->addChildPayment->expects($this->never())->method('addFromNotification');

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
        $this->assertSame(['empty' => null], $this->resultData);
    }

    public function alreadyAppliedProvider()
    {
        return [
            'approved' => ['approved', 'accredited', Order::STATE_PROCESSING, Order::STATE_PROCESSING],
            'pending'  => ['pending', 'pending_waiting_payment', Order::STATE_NEW, 'pending'],
        ];
    }

    /**
     * PSW-5150: without the child authorization transaction of the payment, the notification is still
     * processed, to add it.
     */
    public function testANotificationWhoseChildTransactionIsMissingIsStillApplied()
    {
        $data = $this->proNotification('approved', 'accredited');
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"M-46842012731"}');
        $this->mpApiNotification->method('get')->willReturn($data);
        $payment = $this->paymentAppliedFrom($data);
        $payment->expects($this->once())->method('addTransaction')->with(Transaction::TYPE_AUTH);
        $this->proOrder(Order::STATE_PROCESSING, Order::STATE_PROCESSING, $payment, false);
        $this->fetchStatus->expects($this->once())->method('fetchFromNotification')
            ->with(10, 'M-46842012731')->willReturn($this->createMock(Order::class));

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
    }

    /**
     * PSW-5150: a notification that changes the payment (pending, then approved) adds the child
     * transaction and updates the payment, as before.
     */
    public function testANotificationThatChangesThePaymentIsStillApplied()
    {
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"M-46842012731"}');
        $this->mpApiNotification->method('get')->willReturn($this->proNotification('approved', 'accredited'));
        $payment = $this->paymentAppliedFrom($this->proNotification('pending', 'pending_waiting_payment'));
        $payment->expects($this->once())->method('addTransaction')->with(Transaction::TYPE_AUTH);
        $this->proOrder(Order::STATE_NEW, 'pending', $payment, true);
        $this->fetchStatus->expects($this->once())->method('fetchFromNotification')
            ->willReturn($this->createMock(Order::class));

        $controller->execute();

        $this->assertSame(200, $this->resultCode);
    }

    /**
     * PSW-5150: the 412 of a closed order comes before the resend check, even with the payment applied.
     */
    public function testAClosedOrderAnswers412EvenWhenTheNotificationWasApplied()
    {
        $data = $this->proNotification('approved', 'accredited');
        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"M-46842012731"}');
        $this->mpApiNotification->method('get')->willReturn($data);
        $payment = $this->paymentAppliedFrom($data);
        $payment->expects($this->never())->method('addTransaction');
        $this->proOrder(Order::STATE_CLOSED, Order::STATE_CLOSED, $payment, true);
        $this->fetchStatus->expects($this->never())->method('fetchFromNotification');

        $controller->execute();

        $this->assertSame(412, $this->resultCode);
        $this->assertSame(
            [['error' => 412, 'message' => 'Unavailable.', 'state' => Order::STATE_CLOSED]],
            json_decode(json_encode($this->resultData), true)
        );
    }

    /**
     * Order 10 of a Checkout Pro notification: its order transaction is found by the preference, and its
     * child authorization transaction when $hasChild.
     *
     * @param string  $state
     * @param string  $status
     * @param Payment $payment
     * @param bool    $hasChild
     *
     * @return Order|\PHPUnit\Framework\MockObject\MockObject
     */
    private function proOrder($state, $status, $payment, $hasChild)
    {
        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getOrderId')->willReturn(10);
        $this->transactionRepository->method('getList')->willReturnCallback(
            function ($criteria) use ($transaction, $hasChild) {
                $filters = $this->criteriaFilters[spl_object_hash($criteria)] ?? [];
                $items = [];

                if (($filters['txn_type'] ?? null) === 'order' && $filters['txn_id'] === 'PREF-1') {
                    $items = [$transaction];
                }

                if (($filters['txn_type'] ?? null) === Transaction::TYPE_AUTH
                    && $hasChild
                    && $filters['txn_id'] === '194338053756'
                    && $filters['order_id'] === 10
                ) {
                    $items = [$this->createMock(Transaction::class)];
                }

                $searchResult = $this->createMock(\Magento\Sales\Api\Data\TransactionSearchResultInterface::class);
                $searchResult->method('getItems')->willReturn($items);

                return $searchResult;
            }
        );

        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(10);
        $order->method('getId')->willReturn(10);
        $order->method('getState')->willReturn($state);
        $order->method('getStatus')->willReturn($status);
        $order->method('getPayment')->willReturn($payment);
        $this->orderRepository->method('get')->with(10)->willReturn($order);

        return $order;
    }

    /**
     * A Checkout Pro notification, as the Mercado Pago API returns it.
     *
     * @param string $status
     * @param string $statusDetail
     *
     * @return array
     */
    private function proNotification($status, $statusDetail)
    {
        return [
            'preference_id'    => 'PREF-1',
            'status'           => $status,
            'notification_id'  => 'M-46842012731',
            'payments_details' => $this->notifiedPayments($status, $statusDetail, ['194338053756']),
        ];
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

        if ($stage === 'transaction_lookup') {
            $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));
            $this->transactionRepository->method('getList')->willThrowException($exc);

            return;
        }

        if ($stage === 'child_payments') {
            $this->mpApiNotification->method('get')->willReturn($this->notificationData('pending'));
            $this->orderFor(Order::STATE_NEW);
            $this->fetchStatus->method('fetchFromNotification')->willReturn($this->createMock(Order::class));
            $this->addChildPayment->expects($this->once())->method('addFromNotification')->willThrowException($exc);

            return;
        }

        $this->mpApiNotification->method('get')->willReturn($this->notificationData('approved'));
        $this->orderFor(Order::STATE_NEW);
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
     * Receive a refund notification of the Checkout Pro order 10 (state new, refund applied in the store),
     * with the refund data of simulateRefunds() kept between calls.
     *
     * @param string                                          $refundId
     * @param \PHPUnit\Framework\MockObject\Rule\InvocationOrder $notified    Admin notifications.
     * @param \PHPUnit\Framework\MockObject\Rule\InvocationOrder $childAdded  CheckoutProAddChildPayment calls.
     * @param Exception|null                                  $childFailure Failure of those calls.
     *
     * @return void
     */
    private function receiveRefund($refundId, $notified, $childAdded, $childFailure = null)
    {
        $data = $this->notificationData('refunded');
        $data['payments_details'] = [['id' => 'C-1', 'refunds' => [$refundId => ['metadata' => []]]]];
        $data['refunds_notifying'] = [['id' => $refundId, 'notifying' => true, 'amount' => 10]];

        $controller = $this->buildController(CheckoutPro::class, '{"notification_id":"P-1"}');
        $this->mpApiNotification->method('get')->willReturn($data);

        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getOrderId')->willReturn(10);
        $this->willFindTransactions([$transaction]);

        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(10);
        $order->method('getId')->willReturn(10);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getIncrementId')->willReturn('000000010');
        $order->method('getState')->willReturn(Order::STATE_NEW);
        $this->orderRepository->method('get')->with(10)->willReturn($order);
        $this->config->method('isApplyRefund')->willReturn(true);
        $this->simulateRefunds($order);
        $this->notifier->expects($notified)->method('addCritical');
        $childUpdate = $this->addChildPayment->expects($childAdded)->method('addFromNotification');
        if ($childFailure) {
            $childUpdate->willThrowException($childFailure);
        }

        $controller->execute();
    }

    /**
     * @param string $state
     *
     * @return Order
     */
    private function orderFor($state)
    {
        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getOrderId')->willReturn(10);
        $this->willFindTransactions([$transaction]);

        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(10);
        $order->method('getId')->willReturn(10);
        $order->method('getState')->willReturn($state);
        $order->method('getPayment')->willReturn($this->createMock(Payment::class));
        $this->orderRepository->method('get')->with(10)->willReturn($order);

        return $order;
    }

    /**
     * @param string $status
     *
     * @return array
     */
    private function notificationData($status)
    {
        return [
            'preference_id'    => 'PREF-1',
            'status'           => $status,
            'notification_id'  => 'P-1',
            'payments_details' => [['id' => 'C-1']],
        ];
    }
}
