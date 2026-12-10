<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Model\Order;

use Exception;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Model\MPApi\PaymentLookup;
use MercadoPago\AdbPayment\Model\Order\CancellationVerifier;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CancellationVerifierTest extends TestCase
{
    private const STORE_ID = 1;

    private const INCREMENT_ID = '000000042';

    private const PREFERENCE_ID = '123456-pref';

    private const HEADERS = ['Authorization' => 'Bearer TOKEN'];

    /**
     * @var Config|MockObject
     */
    private $configMock;

    /**
     * @var PaymentLookup|MockObject
     */
    private $paymentLookupMock;

    /**
     * @var CancellationVerifier
     */
    private $verifier;

    protected function setUp(): void
    {
        $this->configMock = $this->createMock(Config::class);
        $this->paymentLookupMock = $this->createMock(PaymentLookup::class);

        $this->verifier = new CancellationVerifier($this->configMock, $this->paymentLookupMock);
    }

    /**
     * @param string|null $preferenceId
     * @param mixed       $savedEnvironment value of mp_is_test on the payment
     *
     * @return Order|MockObject
     */
    private function createOrder(?string $preferenceId = self::PREFERENCE_ID, $savedEnvironment = null, bool $withPayment = true)
    {
        $order = $this->createMock(Order::class);
        $order->method('getExtOrderId')->willReturn($preferenceId);
        $order->method('getStoreId')->willReturn(self::STORE_ID);
        $order->method('getIncrementId')->willReturn(self::INCREMENT_ID);

        if ($withPayment) {
            $payment = $this->getMockBuilder(\stdClass::class)->addMethods(['getAdditionalInformation'])->getMock();
            $payment->method('getAdditionalInformation')
                ->with(Config::PAYMENT_IS_TEST)
                ->willReturn($savedEnvironment);
            $order->method('getPayment')->willReturn($payment);
        } else {
            $order->method('getPayment')->willReturn(null);
        }

        return $order;
    }

    private function withHeaders(): void
    {
        $this->configMock->method('getPaymentQueryClientHeaders')->willReturn(self::HEADERS);
    }

    /**
     * Merchant orders search with the given payment ids per merchant order.
     */
    private function withMerchantOrders(array $paymentIdsByMerchantOrder): void
    {
        $elements = [];
        foreach ($paymentIdsByMerchantOrder as $merchantOrderId => $paymentIds) {
            $payments = [];
            foreach ($paymentIds as $paymentId) {
                $payments[] = ['id' => $paymentId, 'status' => 'ignored, read from the payment'];
            }
            $elements[] = $this->merchantOrder($merchantOrderId, $payments);
        }

        $this->paymentLookupMock->method('searchMerchantOrders')
            ->with(self::PREFERENCE_ID, self::HEADERS)
            ->willReturn(['elements' => $elements, 'total' => count($elements)]);
    }

    /**
     * Merchant order of the order's preference.
     */
    private function merchantOrder(int $merchantOrderId, $payments = [], array $overrides = []): array
    {
        return array_merge(
            [
                'id'                 => $merchantOrderId,
                'preference_id'      => self::PREFERENCE_ID,
                'external_reference' => self::INCREMENT_ID,
                'payments'           => $payments,
            ],
            $overrides
        );
    }

    /**
     * Payment responses by id; an Exception value is thrown.
     */
    private function withPayments(array $payments): void
    {
        $this->paymentLookupMock->method('getPayment')
            ->willReturnCallback(function (string $paymentId, array $headers) use ($payments) {
                $this->assertSame(self::HEADERS, $headers);
                $payment = $payments[$paymentId];
                if ($payment instanceof Exception) {
                    throw $payment;
                }

                return $payment;
            });
    }

    /**
     * Payment response; the id is the one the lookup asked for.
     */
    private function payment(int $paymentId, string $status, $externalReference = self::INCREMENT_ID): array
    {
        return ['id' => $paymentId, 'status' => $status, 'external_reference' => $externalReference];
    }

    private function assertDecision(bool $allowed, string $message, array $result): void
    {
        $this->assertSame(
            [
                'allowed' => $allowed,
                'value'   => $allowed ? CancellationVerifier::VALUE_ALLOWED : CancellationVerifier::VALUE_PRESERVED,
                'message' => $message,
            ],
            $result
        );
    }

    /**
     * @dataProvider missingPreferenceProvider
     */
    public function testOrderWithoutPreferenceIsPreserved(?string $preferenceId): void
    {
        $this->configMock->expects($this->never())->method('getPaymentQueryClientHeaders');
        $this->paymentLookupMock->expects($this->never())->method('searchMerchantOrders');

        $result = $this->verifier->verify($this->createOrder($preferenceId));

        $this->assertDecision(false, CancellationVerifier::MESSAGE_MISSING_IDENTIFIER, $result);
    }

    public function missingPreferenceProvider(): array
    {
        return ['null' => [null], 'empty' => [''], 'blank' => ['  ']];
    }

    public function testOrderWithoutCredentialForItsEnvironmentIsPreserved(): void
    {
        $this->configMock->method('getPaymentQueryClientHeaders')
            ->willThrowException(new LocalizedException(__('No credential')));
        $this->paymentLookupMock->expects($this->never())->method('searchMerchantOrders');

        $result = $this->verifier->verify($this->createOrder(self::PREFERENCE_ID, true));

        $this->assertDecision(false, CancellationVerifier::MESSAGE_PAYMENT_CREDENTIALS_UNAVAILABLE, $result);
    }

    /**
     * @dataProvider savedEnvironmentProvider
     */
    public function testQueriesWithTheCredentialOfTheOrderEnvironment($saved, ?bool $expected, bool $withPayment): void
    {
        $this->configMock->expects($this->once())->method('getPaymentQueryClientHeaders')
            ->with(self::STORE_ID, $expected)
            ->willReturn(self::HEADERS);
        $this->withMerchantOrders([]);

        $this->verifier->verify($this->createOrder(self::PREFERENCE_ID, $saved, $withPayment));
    }

    public function savedEnvironmentProvider(): array
    {
        return [
            'test order'       => [true, true, true],
            'production order' => [false, false, true],
            'legacy order'     => [null, null, true],
            'without payment'  => [null, null, false],
        ];
    }

    public function testPreferenceLookupFailureIsPreserved(): void
    {
        $this->withHeaders();
        $this->paymentLookupMock->method('searchMerchantOrders')->willThrowException(new Exception('timeout'));

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(false, CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_FAILED, $result);
    }

    public function testPaymentBodyThatIsNotAnObjectIsIncomplete(): void
    {
        $this->withHeaders();
        $this->withMerchantOrders([10 => [101]]);
        $this->withPayments(['101' => new \UnexpectedValueException('Invalid JSON was returned by Mercado Pago')]);

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(false, CancellationVerifier::MESSAGE_PAYMENT_RESPONSE_INCOMPLETE, $result);
    }

    public function testPreferenceLookupThatIsNotAListIsIncomplete(): void
    {
        $this->withHeaders();
        $this->paymentLookupMock->method('searchMerchantOrders')
            ->willThrowException(new \UnexpectedValueException('Mercado Pago returned payments that are not a list'));
        $this->paymentLookupMock->expects($this->never())->method('getPayment');

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(false, CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_INCOMPLETE, $result);
    }

    /**
     * @dataProvider incompleteSearchProvider
     */
    public function testIncompletePreferenceLookupIsPreserved(array $search): void
    {
        $this->withHeaders();
        $this->paymentLookupMock->method('searchMerchantOrders')->willReturn($search);
        $this->paymentLookupMock->expects($this->never())->method('getPayment');

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(false, CancellationVerifier::MESSAGE_PREFERENCE_LOOKUP_INCOMPLETE, $result);
    }

    public function incompleteSearchProvider(): array
    {
        $paid = [$this->merchantOrder(1, [['id' => 101]])];

        return [
            'no elements'            => [['total' => 0]],
            'elements not a list'    => [['elements' => 'x', 'total' => 1]],
            'without total'          => [['elements' => $paid]],
            'total null'             => [['elements' => $paid, 'total' => null]],
            'total not a number'     => [['elements' => $paid, 'total' => 'x']],
            'total negative'         => [['elements' => [], 'total' => -1]],
            'total not an integer'   => [['elements' => $paid, 'total' => 1.5]],
            'total boolean'          => [['elements' => $paid, 'total' => true]],
            'total array'            => [['elements' => $paid, 'total' => [1]]],
            'partial page'           => [['elements' => $paid, 'total' => 2]],
            'more than the total'    => [['elements' => [$paid[0], $this->merchantOrder(2)], 'total' => 1]],
            'elements null, total 1' => [['elements' => null, 'total' => 1]],
            'merchant order invalid' => [['elements' => ['x'], 'total' => 1]],
            'without payments'       => [['elements' => [['id' => 1]], 'total' => 1]],
            'payments not a list'    => [['elements' => [$this->merchantOrder(1, 'x')], 'total' => 1]],
            'payment without id'     => [['elements' => [$this->merchantOrder(1, [['status' => 'approved']])], 'total' => 1]],
            'payment id not scalar'  => [['elements' => [$this->merchantOrder(1, [['id' => [1]]])], 'total' => 1]],
            'payment id not numeric' => [['elements' => [$this->merchantOrder(1, [['id' => 'abc']])], 'total' => 1]],
            'payment not an object'  => [['elements' => [$this->merchantOrder(1, ['x'])], 'total' => 1]],
        ];
    }

    /**
     * @dataProvider preferenceWithoutPaymentProvider
     */
    public function testPreferenceWithoutPaymentIsCanceled(array $search): void
    {
        $this->withHeaders();
        $this->paymentLookupMock->method('searchMerchantOrders')->willReturn($search);
        $this->paymentLookupMock->expects($this->never())->method('getPayment');

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(true, CancellationVerifier::MESSAGE_PREFERENCE_WITHOUT_PAYMENT, $result);
    }

    public function preferenceWithoutPaymentProvider(): array
    {
        return [
            'elements null'                   => [['elements' => null, 'total' => 0]],
            'no merchant order'               => [['elements' => [], 'total' => 0]],
            'merchant order without payment'  => [['elements' => [$this->merchantOrder(1)], 'total' => 1]],
            'total as a numeric string'       => [['elements' => [$this->merchantOrder(1)], 'total' => '1']],
        ];
    }

    /**
     * @dataProvider unlinkedMerchantOrderProvider
     */
    public function testMerchantOrderOfAnotherPreferenceOrOrderIsPreserved(array $overrides): void
    {
        $this->withHeaders();
        $this->paymentLookupMock->method('searchMerchantOrders')->willReturn([
            'elements' => [$this->merchantOrder(1), $this->merchantOrder(2, [], $overrides)],
            'total'    => 2,
        ]);
        $this->paymentLookupMock->expects($this->never())->method('getPayment');

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(false, CancellationVerifier::MESSAGE_PAYMENT_LINK_MISMATCH, $result);
    }

    public function unlinkedMerchantOrderProvider(): array
    {
        return [
            'other preference'            => [['preference_id' => 'other-pref']],
            'without preference'          => [['preference_id' => null]],
            'other external reference'    => [['external_reference' => '000000043']],
            'without external reference'  => [['external_reference' => null]],
            'external reference as array' => [['external_reference' => [self::INCREMENT_ID]]],
        ];
    }

    public function testApprovedPaymentIsPreservedWithoutReadingTheOthers(): void
    {
        $this->withHeaders();
        $this->withMerchantOrders([10 => [101, 102], 11 => [111]]);

        $this->paymentLookupMock->expects($this->exactly(2))->method('getPayment')
            ->willReturnCallback(function (string $paymentId) {
                $this->assertContains($paymentId, ['101', '102']);

                return $paymentId === '101' ? $this->payment(101, 'rejected') : $this->payment(102, 'approved');
            });

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(false, CancellationVerifier::MESSAGE_APPROVED_PAYMENT_FOUND, $result);
    }

    /**
     * @dataProvider openStatusProvider
     */
    public function testOpenPaymentIsPreserved(string $status): void
    {
        $this->withHeaders();
        $this->withMerchantOrders([10 => [101, 102]]);
        $this->withPayments(['101' => $this->payment(101, 'rejected'), '102' => $this->payment(102, $status)]);

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(false, CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN, $result);
    }

    public function openStatusProvider(): array
    {
        return [
            'pending'      => ['pending'],
            'in_process'   => ['in_process'],
            'authorized'   => ['authorized'],
            'in_mediation' => ['in_mediation'],
        ];
    }

    /**
     * @dataProvider terminalStatusProvider
     */
    public function testAllPaymentsTerminalIsCanceled(array $statuses): void
    {
        $this->withHeaders();
        $paymentIds = range(101, 100 + count($statuses));
        $this->withMerchantOrders([10 => $paymentIds]);

        $payments = [];
        foreach ($statuses as $index => $status) {
            $payments[(string) $paymentIds[$index]] = $this->payment($paymentIds[$index], $status);
        }
        $this->withPayments($payments);

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(true, CancellationVerifier::MESSAGE_ALL_KNOWN_PAYMENTS_TERMINAL, $result);
    }

    public function terminalStatusProvider(): array
    {
        return [
            'cancelled'    => [['cancelled']],
            'rejected'     => [['rejected']],
            'refunded'     => [['refunded']],
            'charged_back' => [['charged_back']],
            'all of them'  => [['cancelled', 'rejected', 'refunded', 'charged_back']],
        ];
    }

    public function testPaymentLookupFailureIsPreserved(): void
    {
        $this->withHeaders();
        $this->withMerchantOrders([10 => [101, 102]]);
        $this->withPayments(['101' => $this->payment(101, 'rejected'), '102' => new Exception('HTTP 500')]);

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(false, CancellationVerifier::MESSAGE_PAYMENT_LOOKUP_FAILED, $result);
    }

    /**
     * @dataProvider incompletePaymentProvider
     */
    public function testIncompletePaymentResponseIsPreserved(array $payment): void
    {
        $this->withHeaders();
        $this->withMerchantOrders([10 => [101]]);
        $this->withPayments(['101' => $payment]);

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(false, CancellationVerifier::MESSAGE_PAYMENT_RESPONSE_INCOMPLETE, $result);
    }

    public function incompletePaymentProvider(): array
    {
        return [
            'without status'             => [['id' => 101, 'external_reference' => self::INCREMENT_ID]],
            'empty status'               => [['id' => 101, 'status' => '', 'external_reference' => self::INCREMENT_ID]],
            'status not a string'        => [['id' => 101, 'status' => 1, 'external_reference' => self::INCREMENT_ID]],
            'without external reference' => [['id' => 101, 'status' => 'approved']],
            'without id'                 => [['status' => 'rejected', 'external_reference' => self::INCREMENT_ID]],
            'id null'                    => [['id' => null, 'status' => 'rejected', 'external_reference' => self::INCREMENT_ID]],
        ];
    }

    public function testUnknownPaymentStatusIsPreserved(): void
    {
        $this->withHeaders();
        $this->withMerchantOrders([10 => [101]]);
        $this->withPayments(['101' => $this->payment(101, 'some_new_status')]);

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(false, CancellationVerifier::MESSAGE_PAYMENT_STATUS_UNKNOWN, $result);
    }

    /**
     * @dataProvider mismatchedReferenceProvider
     */
    public function testPaymentOfAnotherOrderIsPreserved($externalReference): void
    {
        $this->withHeaders();
        $this->withMerchantOrders([10 => [101]]);
        $this->withPayments(['101' => $this->payment(101, 'approved', $externalReference)]);

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(false, CancellationVerifier::MESSAGE_PAYMENT_LINK_MISMATCH, $result);
    }

    public function mismatchedReferenceProvider(): array
    {
        return [
            'other order' => ['000000043'],
            'null'        => [null],
            'not scalar'  => [[self::INCREMENT_ID]],
        ];
    }

    /**
     * @dataProvider otherPaymentIdProvider
     */
    public function testPaymentReadWithAnotherIdIsPreserved($returnedId): void
    {
        $this->withHeaders();
        $this->withMerchantOrders([10 => [101]]);
        $this->withPayments([
            '101' => ['id' => $returnedId, 'status' => 'rejected', 'external_reference' => self::INCREMENT_ID],
        ]);

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(false, CancellationVerifier::MESSAGE_PAYMENT_LINK_MISMATCH, $result);
    }

    public function otherPaymentIdProvider(): array
    {
        return [
            'other attempt of the order' => [1],
            'other id as a string'       => ['102'],
            'not scalar'                 => [[101]],
        ];
    }

    /**
     * @dataProvider sameIdProvider
     */
    public function testPaymentReadWithTheSameIdIsAccepted($returnedId): void
    {
        $this->withHeaders();
        $this->withMerchantOrders([10 => [101]]);
        $this->withPayments([
            '101' => ['id' => $returnedId, 'status' => 'rejected', 'external_reference' => self::INCREMENT_ID],
        ]);

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(true, CancellationVerifier::MESSAGE_ALL_KNOWN_PAYMENTS_TERMINAL, $result);
    }

    public function sameIdProvider(): array
    {
        return ['integer' => [101], 'string' => ['101']];
    }

    public function testQueryHeadersUseTheCredentialOfTheOrderEnvironment(): void
    {
        $this->configMock->expects($this->once())->method('getPaymentQueryClientHeaders')
            ->with(self::STORE_ID, true)
            ->willReturn(self::HEADERS);

        $this->assertSame(self::HEADERS, $this->verifier->getQueryHeaders($this->createOrder(self::PREFERENCE_ID, true)));
    }

    public function testOpenPaymentWinsOverTheOtherPreserveReasons(): void
    {
        $this->withHeaders();
        $this->withMerchantOrders([10 => [101, 102, 103, 104, 105]]);
        $this->withPayments([
            '101' => $this->payment(101, 'mystery'),
            '102' => ['id' => 102],
            '103' => new Exception('timeout'),
            '104' => $this->payment(104, 'rejected', 'other'),
            '105' => $this->payment(105, 'pending'),
        ]);

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(false, CancellationVerifier::MESSAGE_PAYMENT_STILL_OPEN, $result);
    }

    public function testRepeatedPaymentIdIsReadOnce(): void
    {
        $this->withHeaders();
        $this->withMerchantOrders([10 => [101], 11 => [101]]);
        $this->paymentLookupMock->expects($this->once())->method('getPayment')
            ->with('101', self::HEADERS)
            ->willReturn($this->payment(101, 'cancelled'));

        $result = $this->verifier->verify($this->createOrder());

        $this->assertDecision(true, CancellationVerifier::MESSAGE_ALL_KNOWN_PAYMENTS_TERMINAL, $result);
    }
}
