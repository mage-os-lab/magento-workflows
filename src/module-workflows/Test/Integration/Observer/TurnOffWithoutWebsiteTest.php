<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Observer;

use Magento\Framework\Registry;
use Magento\Store\Model\Website;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class TurnOffWithoutWebsiteTest extends TestCase
{
    use WorkflowEngineTestTrait;

    public function testAWorkflowOnlyForADeletedWebsiteDoesNotRunForTheWholeShop(): void
    {
        $website = $this->om()->create(Website::class)->setData(['code' => 'gone', 'name' => 'Pop-up shop'])->save();
        $only = $this->createForWebsites([(int) $website->getId()]);
        $also = $this->createForWebsites([(int) $website->getId(), 1]);
        $all = $this->createForWebsites([]);

        $this->om()->get(Registry::class)->unregister('isSecureArea');
        $this->om()->get(Registry::class)->register('isSecureArea', true);
        $website->delete();

        $this->assertSame(WorkflowInterface::STATUS_DISABLED, $this->load($only)->getStatus());
        $this->assertSame(WorkflowInterface::STATUS_ENABLED, $this->load($also)->getStatus());
        $this->assertSame([1], $this->load($also)->getWebsiteIds());
        $this->assertSame(WorkflowInterface::STATUS_ENABLED, $this->load($all)->getStatus());
        $message = $this->db()->fetchRow(
            $this->db()->select()->from($this->table('adminnotification_inbox'))->order('notification_id DESC')
        );
        $this->assertStringContainsString('Pop-up shop', $message['description']);
    }

    /**
     * @param int[] $websiteIds
     */
    private function createForWebsites(array $websiteIds): int
    {
        return (int) $this->createWorkflow([
            'websiteIds' => $websiteIds,
            'definition' => ['schema' => 4, 'entry' => 's1', 'steps' => ['s1' => [
                'type' => 'action',
                'action' => 'notify.admin',
                'config' => ['title' => 'New order'],
                'next' => null,
            ]]],
        ])->getWorkflowId();
    }

    private function load(int $workflowId): WorkflowInterface
    {
        return $this->om()->get(WorkflowRepositoryInterface::class)->getById($workflowId);
    }
}
