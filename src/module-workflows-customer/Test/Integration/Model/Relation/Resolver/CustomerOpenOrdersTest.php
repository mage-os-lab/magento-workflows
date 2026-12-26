<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Integration\Model\Relation\Resolver;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\WorkflowsCustomer\Model\Relation\Resolver\CustomerOpenOrders;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 */
class CustomerOpenOrdersTest extends TestCase
{
    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testFindsTheOpenOrdersOfTheCustomerNewestFirst(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $customer = $objectManager->get(CustomerRepositoryInterface::class)->get('customer@example.com');
        $db = $objectManager->get(ResourceConnection::class)->getConnection('sales');
        $ids = [];
        foreach (['new', 'processing', 'holded', 'complete', 'closed', 'canceled'] as $month => $state) {
            $db->insert($db->getTableName('sales_order'), [
                'customer_id' => $customer->getId(), 'state' => $state, 'created_at' => sprintf('2026-%02d-01', $month + 1),
            ]);
            $ids[$state] = (int) $db->lastInsertId();
        }
        $db->insert($db->getTableName('sales_order'), ['state' => 'new']);
        $resolver = $objectManager->create(CustomerOpenOrders::class);

        $this->assertSame(
            [$ids['holded'], $ids['processing'], $ids['new']],
            $resolver->resolveIds(new DataObject(['entity_id' => $customer->getId()]), null)
        );
        $this->assertSame([], $resolver->resolveIds(new DataObject(['entity_id' => 0]), null));

        $db->insert($db->getTableName('sales_order'), ['state' => 'new', 'customer_email' => 'guest@example.com']);
        $this->assertSame(
            [(int) $db->lastInsertId()],
            $resolver->resolveIds(new DataObject(['email' => 'guest@example.com']), null)
        );
    }
}
