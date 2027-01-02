<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Model;

use Magento\Backend\Model\Menu\Config;
use Magento\Framework\Acl\AclResource\ProviderInterface;
use Magento\Framework\Module\Manager;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Everything about workflows is in one group of the menu, also for people who may do nothing else
 *
 * @magentoAppArea adminhtml
 */
class MenuTest extends TestCase
{
    private const GROUP = 'MageOS_Workflows::automation';

    public function testAllEntriesAreInOneGroup(): void
    {
        $group = Bootstrap::getObjectManager()->get(Config::class)->getMenu()->get(self::GROUP);

        self::assertNotNull($group);
        $titles = [];
        foreach ($group->getChildren() as $item) {
            $titles[] = $item->getTitle();
        }
        $expected = ['Workflows', 'Runs'];
        if (Bootstrap::getObjectManager()->get(Manager::class)->isEnabled('MageOS_WorkflowsApprovals')) {
            $expected[] = 'Approvals';
        }
        self::assertSame([...$expected, 'Templates', 'Connections', 'Settings'], $titles);
    }

    public function testThePermissionsAreBelowMarketing(): void
    {
        $resources = Bootstrap::getObjectManager()->get(ProviderInterface::class)->getAclResources();

        // A role gets all parents of what is chosen, and without Marketing there would be no menu to open
        $path = [];
        self::assertTrue($this->find('MageOS_Workflows::view', $resources, $path));
        self::assertSame(
            ['Magento_Backend::admin', 'Magento_Backend::marketing', 'MageOS_Workflows::workflows'],
            array_slice($path, 0, 3)
        );
    }

    /**
     * @param array<int, array<string, mixed>> $resources
     * @param string[] $path
     */
    private function find(string $id, array $resources, array &$path): bool
    {
        foreach ($resources as $resource) {
            $path[] = $resource['id'];
            if ($resource['id'] === $id || $this->find($id, $resource['children'] ?? [], $path)) {
                return true;
            }
            array_pop($path);
        }
        return false;
    }
}
