<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Test\Integration\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\WorkflowFactory;
use MageOS\WorkflowsAdminExtension\Model\WorkflowCountProvider;
use PHPUnit\Framework\TestCase;

/**
 * The strip above the lists of orders, customers and products (GridStrip) shows these counts. This
 * suite pins that they are computed from the real WorkflowRepositoryInterface::getList and cached
 * via the real CacheInterface.
 *
 * @magentoDbIsolation enabled
 */
class WorkflowCountProviderTest extends TestCase
{
    private WorkflowCountProvider $countProvider;
    private WorkflowRepositoryInterface $workflowRepository;
    private WorkflowFactory $workflowFactory;
    private CacheInterface $cache;
    private ResourceConnection $resourceConnection;

    protected function setUp(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $this->countProvider = $objectManager->get(WorkflowCountProvider::class);
        $this->workflowRepository = $objectManager->get(WorkflowRepositoryInterface::class);
        $this->workflowFactory = $objectManager->get(WorkflowFactory::class);
        $this->cache = $objectManager->get(CacheInterface::class);
        $this->resourceConnection = $objectManager->get(ResourceConnection::class);

        // Every test in this suite reads counts scoped to entity types it
        // seeds itself, but the cache is process-wide keyed by entity type —
        // clear this tag first so a prior test's cached value never leaks in.
        $this->cache->clean([WorkflowCountProvider::CACHE_TAG]);
    }

    public function testCountsAreZeroForAnEntityTypeWithNoWorkflows(): void
    {
        $counts = $this->countProvider->getCounts('quote');
        $this->assertSame(['enabled' => 0, 'total' => 0], $counts);
    }

    public function testCountsDistinguishEnabledFromTotalPerEntityType(): void
    {
        $this->saveWorkflow('count fixture enabled', 'sales_order', WorkflowInterface::STATUS_ENABLED);
        $this->saveWorkflow('count fixture disabled', 'sales_order', WorkflowInterface::STATUS_DISABLED);
        $this->saveWorkflow('count fixture shadow', 'sales_order', WorkflowInterface::STATUS_SHADOW);
        $this->saveWorkflow('count fixture other type', 'catalog_product', WorkflowInterface::STATUS_ENABLED);

        $this->assertSame(['enabled' => 1, 'total' => 3], $this->countProvider->getCounts('sales_order'));
        $this->assertSame(['enabled' => 1, 'total' => 1], $this->countProvider->getCounts('catalog_product'));
    }

    public function testResultIsCachedUntilTheTagIsInvalidated(): void
    {
        $this->saveWorkflow('count cache fixture', 'newsletter_subscriber', WorkflowInterface::STATUS_ENABLED);
        $first = $this->countProvider->getCounts('newsletter_subscriber');
        $this->assertSame(['enabled' => 1, 'total' => 1], $first);

        // Delete the row directly via SQL, bypassing the repository (and
        // therefore bypassing InvalidateCountCache) so the cache entry is
        // NOT invalidated by this write.
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('mageos_workflow');
        $connection->delete($table, ['entity_type = ?' => 'newsletter_subscriber']);

        $stillCached = $this->countProvider->getCounts('newsletter_subscriber');
        $this->assertSame($first, $stillCached, 'Uncached invalidation path must not change the served counts');

        $this->cache->clean([WorkflowCountProvider::CACHE_TAG]);
        $fresh = $this->countProvider->getCounts('newsletter_subscriber');
        $this->assertSame(['enabled' => 0, 'total' => 0], $fresh, 'After explicit cache invalidation, counts must reflect the real DB state');
    }

    private function saveWorkflow(string $name, string $entityType, int $status): void
    {
        $workflow = $this->workflowFactory->create();
        $workflow->setName($name);
        $workflow->setStatus($status);
        $workflow->setTriggerType(WorkflowInterface::TRIGGER_TYPE_MANUAL);
        $workflow->setEntityType($entityType);
        $workflow->setDefinition('{"schema":1,"entry":"end","steps":{"end":{"type":"stop"}}}');
        $this->workflowRepository->save($workflow);
    }
}
