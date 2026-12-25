<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Setup;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\WorkflowsSales\Setup\Patch\Data\AllowFraudStatusOnHold;
use PHPUnit\Framework\TestCase;

class FraudStatusTest extends TestCase
{
    /**
     * @magentoDbIsolation enabled
     */
    public function testTheNewAssignmentPreservesStorefrontVisibilityAndExistingChoices(): void
    {
        $manager = Bootstrap::getObjectManager();
        $resource = $manager->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $table = $resource->getTableName('sales_order_status_state');
        $held = ['status = ?' => Order::STATUS_FRAUD, 'state = ?' => Order::STATE_HOLDED];
        $db->delete($table, $held);
        $db->update($table, ['visible_on_front' => 0], ['status = ?' => Order::STATUS_FRAUD]);
        $visibility = $db->select()->from($table, 'visible_on_front')
            ->where('status = ?', Order::STATUS_FRAUD)->where('state = ?', Order::STATE_HOLDED);
        $patch = $manager->get(AllowFraudStatusOnHold::class);
        $patch->apply();
        $this->assertSame('0', (string) $db->fetchOne($visibility));

        $db->update($table, ['visible_on_front' => 1], ['status = ?' => Order::STATUS_FRAUD]);
        $db->update($table, ['visible_on_front' => 0], $held);
        $patch->apply();
        $this->assertSame('0', (string) $db->fetchOne($visibility));
        $db->delete($table, $held);
        $patch->apply();
        $this->assertSame('1', (string) $db->fetchOne($visibility));
    }
}
