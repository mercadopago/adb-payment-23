<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace Tests\Unit\Plugin;

use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\DataObject;
use Magento\Quote\Api\Data\TotalSegmentInterface;
use Magento\Quote\Model\Cart\TotalsConverter;
use Magento\Quote\Model\Cart\TotalSegment;
use MercadoPago\AdbPayment\Plugin\FinanceCostTotalSegmentBaseAmount;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class FinanceCostTotalSegmentBaseAmountTest extends TestCase
{
    private const EXTENSION = 'Magento\Quote\Api\Data\TotalSegmentExtensionInterface';

    /**
     * @var ExtensionAttributesFactory|MockObject
     */
    private $factory;

    /**
     * @var FinanceCostTotalSegmentBaseAmount
     */
    private $plugin;

    protected function setUp(): void
    {
        $this->factory = $this->createMock(ExtensionAttributesFactory::class);
        $this->plugin = new FinanceCostTotalSegmentBaseAmount($this->factory);
    }

    /**
     * Extension attributes object; the interface is generated, so it may not exist in the test run.
     */
    private function extension(): MockObject
    {
        require_once __DIR__ . '/_files/TotalSegmentExtensionInterface.php';
        $builder = $this->getMockBuilder(self::EXTENSION);

        if (method_exists(self::EXTENSION, 'setBaseFinanceCostAmount')) {
            return $builder->getMockForAbstractClass();
        }

        // Generated before this attribute was declared.
        return $builder->addMethods(['setBaseFinanceCostAmount'])->getMockForAbstractClass();
    }

    private function segment($extension): MockObject
    {
        $segment = $this->getMockBuilder(TotalSegment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getExtensionAttributes', 'setExtensionAttributes'])
            ->getMock();
        $segment->method('getExtensionAttributes')->willReturn($extension);

        return $segment;
    }

    private function process(array $segments, array $addressTotals): array
    {
        return $this->plugin->afterProcess($this->createMock(TotalsConverter::class), $segments, $addressTotals);
    }

    public function testBaseAmount_isSetOnNewExtensionAttributes(): void
    {
        $extension = $this->extension();
        $extension->expects($this->once())->method('setBaseFinanceCostAmount')->with(12.91);
        $this->factory->expects($this->once())->method('create')
            ->with(TotalSegmentInterface::class)->willReturn($extension);
        $segment = $this->segment(null);
        $segment->expects($this->once())->method('setExtensionAttributes')->with($extension);

        $segments = ['finance_cost_amount' => $segment];
        $result = $this->process($segments, [
            'finance_cost_amount' => new DataObject(['code' => 'finance_cost_amount', 'value' => 2.45, 'base_value' => 12.91]),
        ]);

        $this->assertSame($segments, $result);
    }

    public function testBaseAmount_isAddedToExistingExtensionAttributes(): void
    {
        $extension = $this->extension();
        $extension->expects($this->once())->method('setBaseFinanceCostAmount')->with(-5.0);
        $this->factory->expects($this->never())->method('create');
        $segment = $this->segment($extension);
        $segment->expects($this->once())->method('setExtensionAttributes')->with($extension);

        $this->process(['finance_cost_amount' => $segment], [
            'finance_cost_amount' => new DataObject(['value' => -1.0, 'base_value' => '-5']),
        ]);
    }

    /**
     * @dataProvider untouchedProvider
     */
    public function testOtherSegments_orMissingBaseAmount_areUntouched(array $addressTotals): void
    {
        $this->factory->expects($this->never())->method('create');
        $segment = $this->segment(null);
        $segment->expects($this->never())->method('setExtensionAttributes');

        $this->process(['finance_cost_amount' => $segment, 'grand_total' => $this->segment(null)], $addressTotals);
    }

    public function untouchedProvider(): array
    {
        return [
            'no finance cost total'   => [['grand_total' => new DataObject(['value' => 10])]],
            'no base value'           => [['finance_cost_amount' => new DataObject(['value' => 2.45])]],
            'non numeric base value'  => [['finance_cost_amount' => new DataObject(['value' => 2.45, 'base_value' => 'x'])]],
        ];
    }

    public function testWithoutFinanceCostSegment_returnsSegmentsUnchanged(): void
    {
        $this->factory->expects($this->never())->method('create');
        $segments = ['grand_total' => $this->segment(null)];

        $this->assertSame($segments, $this->process($segments, [
            'finance_cost_amount' => new DataObject(['base_value' => 1.0]),
        ]));
    }
}
