<?php

namespace Tests\Unit\Cron;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use MercadoPago\AdbPayment\Cron\FetchPaymentMethodsOffOrderStatus;
use MercadoPago\AdbPayment\Gateway\Config\ConfigPaymentMethodsOff;
use MercadoPago\AdbPayment\Model\Console\Command\Notification\FetchStatus;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Method, cursor flag and log label of the cron; batches and cursor in AbstractFetchOrderStatusTest.
 */
class FetchPaymentMethodsOffOrderStatusTest extends TestCase
{
    public function testReconcilesThePendingOrdersOfTheMethodWithItsOwnCursor()
    {
        $where = [];
        $select = $this->createMock(Select::class);
        $select->expects($this->once())
            ->method('join')
            ->with(['sop' => 'prefix_sales_order_payment'], 'main_table.entity_id = sop.parent_id', [])
            ->willReturnSelf();
        $select->method('where')->willReturnCallback(function ($condition, $value) use ($select, &$where) {
            $where[$condition] = $value;

            return $select;
        });
        $select->method('reset')->willReturnSelf();
        $select->method('columns')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $select->method('from')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn('42');
        $connection->method('fetchCol')->willReturn(['41']);

        $collection = $this->createMock(Collection::class);
        $collection->method('addFieldToFilter')->with('state', Order::STATE_NEW)->willReturnSelf();
        $collection->method('getSelect')->willReturn($select);
        $collection->method('getTable')->with('sales_order_payment')->willReturn('prefix_sales_order_payment');
        $collection->method('getMainTable')->willReturn('prefix_sales_order');
        $collection->method('getConnection')->willReturn($connection);
        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $flagManager = $this->createMock(FlagManager::class);
        $flagManager->expects($this->once())->method('getFlagData')->with('mercadopago_fetch_payment_methods_off_order_status_cursor')->willReturn(null);
        $flagManager->expects($this->once())
            ->method('saveFlag')
            ->with('mercadopago_fetch_payment_methods_off_order_status_cursor', ['last_id' => 0, 'max_id' => null]);

        $fetchStatus = $this->createMock(FetchStatus::class);
        $fetchStatus->expects($this->once())
            ->method('reconcile')
            ->with(41)
            ->willReturn(FetchStatus::REASON_UPDATE_FAILED);

        $debug = [];
        $logger = $this->createMock(Logger::class);
        $logger->method('debug')->willReturnCallback(function (array $data) use (&$debug) {
            $debug[] = $data['fetch'];
        });

        $systemLogger = $this->createMock(LoggerInterface::class);
        $systemLogger->expects($this->once())
            ->method('warning')
            ->with('Mercado Pago Payment Methods Off status reconciliation: orders not updated', $this->callback(
                function (array $summary) {
                    return $summary['fetched'] === 1 && $summary['failed'] === 1 && $summary['max_id'] === 42;
                }
            ));

        (new FetchPaymentMethodsOffOrderStatus($logger, $fetchStatus, $collectionFactory, $flagManager, $systemLogger))->execute();

        $this->assertSame(ConfigPaymentMethodsOff::METHOD, $where['sop.method = ?']);
        $this->assertSame(0, $where['main_table.entity_id > ?']);
        $this->assertSame(42, $where['main_table.entity_id <= ?']);
        $this->assertSame(['Fetch Status Payment Methods Off for Order Id 41', 'Fetch Status Payment Methods Off run'], $debug);
    }
}
