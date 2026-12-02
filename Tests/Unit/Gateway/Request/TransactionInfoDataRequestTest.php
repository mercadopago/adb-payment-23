<?php

namespace Tests\Unit\Gateway\Request;

use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\Data\OrderAdapterInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Gateway\Config\ConfigTwoCc;
use MercadoPago\AdbPayment\Gateway\Request\TransactionInfoDataRequest;
use MercadoPago\AdbPayment\Gateway\SubjectReader;
use PHPUnit\Framework\TestCase;

class TransactionInfoDataRequestTest extends TestCase
{
    /**
     * Decimals used by Config::formatPrice (0 for MCO and MLC sites).
     *
     * @var int
     */
    private $priceDecimals = 2;

    /**
     * @var string
     */
    private $siteId = 'MLB';

    /**
     * @var TransactionInfoDataRequest
     */
    private $request;

    public function setUp(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('formatPrice')->willReturnCallback(
            function ($amount) {
                return round((float) $amount, $this->priceDecimals);
            }
        );
        $config->method('getMpSiteId')->willReturnCallback(
            function () {
                return $this->siteId;
            }
        );

        $this->request = new TransactionInfoDataRequest(
            $this->createMock(SubjectReader::class),
            $config,
            $this->createMock(ConfigTwoCc::class)
        );
    }

    public function testBuildsTransactionInfoWhenCardAmountsMatchOrderTotal()
    {
        $result = $this->request->build($this->buildSubject(100.00, [
            'card_0_amount'       => '60.00',
            'card_0_installments' => '3',
            'card_0_number_token' => 'token-0',
            'card_0_type'         => 'VISA',
            'card_1_amount'       => '40.00',
            'card_1_number_token' => 'token-1',
            'card_1_type'         => 'Master',
        ]));

        $this->assertSame(
            [
                [
                    'transaction_amount' => 60.00,
                    'installments'       => 3,
                    'token'              => 'token-0',
                    'payment_method_id'  => 'visa',
                ],
                [
                    'transaction_amount' => 40.00,
                    'installments'       => 1,
                    'token'              => 'token-1',
                    'payment_method_id'  => 'master',
                ],
            ],
            $result[TransactionInfoDataRequest::TRANSACTION_INFO]
        );
    }

    public function testAcceptsRoundingDifferenceWithinTolerance()
    {
        $result = $this->request->build($this->buildSubject(100.00, [
            'card_0_amount' => '33.33',
            'card_1_amount' => '66.66',
        ]));

        $this->assertCount(2, $result[TransactionInfoDataRequest::TRANSACTION_INFO]);
    }

    /**
     * @dataProvider siteWithoutDecimalsProvider
     *
     * @param string $siteId
     * @param string $secondAmount
     */
    public function testAcceptsOneUnitDifferenceForSiteWithoutDecimals($siteId, $secondAmount)
    {
        $this->priceDecimals = 0;
        $this->siteId = $siteId;

        $result = $this->request->build($this->buildSubject(100001.00, [
            'card_0_amount' => '50000',
            'card_1_amount' => $secondAmount,
        ]));

        $this->assertCount(2, $result[TransactionInfoDataRequest::TRANSACTION_INFO]);
    }

    /**
     * @return array
     */
    public function siteWithoutDecimalsProvider()
    {
        return [
            'MCO exact'          => ['MCO', '50001'],
            'MCO one unit below' => ['MCO', '50000'],
            'MLC one unit above' => ['MLC', '50002'],
            'MLC rounded half'   => ['MLC', '50000.6'],
        ];
    }

    public function testRefusesMoreThanOneUnitDifferenceForSiteWithoutDecimals()
    {
        $this->priceDecimals = 0;
        $this->siteId = 'MCO';

        $this->expectException(LocalizedException::class);

        $this->request->build($this->buildSubject(100001.00, [
            'card_0_amount' => '50000',
            'card_1_amount' => '49999',
        ]));
    }

    public function testRefusesOneUnitDifferenceForSiteWithDecimals()
    {
        $this->expectException(LocalizedException::class);

        $this->request->build($this->buildSubject(100.00, [
            'card_0_amount' => '50.00',
            'card_1_amount' => '49.00',
        ]));
    }

    /**
     * @dataProvider mismatchProvider
     *
     * @param mixed $firstAmount
     * @param mixed $secondAmount
     */
    public function testRefusesPaymentWhenCardAmountsDoNotMatchOrderTotal($firstAmount, $secondAmount)
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The card amounts do not match the order total.');

        $this->request->build($this->buildSubject(100.00, [
            'card_0_amount' => $firstAmount,
            'card_1_amount' => $secondAmount,
        ]));
    }

    /**
     * @return array
     */
    public function mismatchProvider()
    {
        return [
            'sum below the order total'  => ['10.00', '10.00'],
            'sum above the order total'  => ['60.00', '60.00'],
            'just outside the tolerance' => ['50.00', '49.98'],
            'negative card amount'       => ['-50.00', '150.00'],
            'zero card amount'           => ['0', '100.00'],
            'missing card amount'        => ['100.00', null],
            'non numeric card amount'    => ['abc', '100.00'],
            'infinite card amount'       => ['1e400', '100.00'],
        ];
    }

    /**
     * @param float $grandTotal
     * @param array $additionalInformation
     *
     * @return array
     */
    private function buildSubject($grandTotal, array $additionalInformation)
    {
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getGrandTotal'])
            ->getMock();
        $order->method('getGrandTotal')->willReturn($grandTotal);

        $payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrder', 'getAdditionalInformation'])
            ->getMock();
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            function ($key) use ($additionalInformation) {
                return isset($additionalInformation[$key]) ? $additionalInformation[$key] : null;
            }
        );

        $orderAdapter = $this->createMock(OrderAdapterInterface::class);
        $orderAdapter->method('getStoreId')->willReturn(1);

        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getPayment')->willReturn($payment);
        $paymentDO->method('getOrder')->willReturn($orderAdapter);

        return ['payment' => $paymentDO];
    }
}
