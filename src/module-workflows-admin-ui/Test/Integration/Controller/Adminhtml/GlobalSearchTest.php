<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\TestFramework\Bootstrap;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who looks for "automation" in the search at the top finds the workflows first
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class GlobalSearchTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /**
     * @var string
     */
    protected $uri = 'backend/admin/index/globalSearch';

    /**
     * The search answers without the permission, too
     *
     * @inheritDoc
     */
    public function testAclNoAccess()
    {
        $this->expectNotToPerformAssertions();
    }

    /**
     * @param string[] $denied
     * @param string[] $expected
     */
    #[DataProvider('queries')]
    public function testFindsPagesAndWorkflows(string $query, array $denied, array $expected): void
    {
        $this->createWorkflow(['name' => 'Thank 100% of VIPs', 'definition' => [
            'schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']],
        ]]);
        $acl = $this->_objectManager->get(Builder::class)->getAcl();
        foreach ($denied as $permission) {
            $acl->deny(Bootstrap::ADMIN_ROLE_ID, $permission);
        }
        $this->getRequest()->setQueryValue(['query' => $query]);
        $this->dispatch($this->uri);
        $items = json_decode((string) $this->getResponse()->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($expected, array_slice(array_column(array_filter(
            $items,
            static fn (array $item): bool => in_array($item['type'] ?? '', ['Page', 'Workflow'], true)
        ), 'name'), 0, 3));
        if ($expected !== []) {
            self::assertSame($expected[0], $items[0]['name']);
        }
    }

    /**
     * @return array<string, array{string, string[], string[]}>
     */
    public static function queries(): array
    {
        return [
            'what others call it' => ['Automat', [], ['Workflows', 'Runs', 'Templates']],
            'a page' => ['templ', [], ['Templates']],
            'without the permission' => ['templ', ['MageOS_Workflows::manage'], []],
            'a workflow' => ['100% of', [], ['Thank 100% of VIPs']],
            'without the permission for workflows' => ['100% of', ['MageOS_Workflows::view'], []],
            'too short' => ['wo', [], []],
        ];
    }
}
