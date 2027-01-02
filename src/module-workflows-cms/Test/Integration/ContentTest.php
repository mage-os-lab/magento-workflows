<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCms\Test\Integration;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\Data\BlockInterface;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * Pages and blocks that somebody edits
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class ContentTest extends TestCase
{
    use RunsWorkflows;

    protected function setUp(): void
    {
        $this->holdQueue();
    }

    public function testNewAndChangedPages(): void
    {
        $log = [['flow.log', ['message' => '{{ trigger.title }} ({{ trigger.identifier }})']]];
        $created = $this->workflow('cms.page.created', 'cms_page', $log);
        $updated = $this->workflow(
            'cms.page.updated',
            'cms_page',
            $log,
            $this->condition('MageOS\WorkflowsCms\Model\Rule\Condition\Page', 'is_active', '==', '1')
        );
        $pages = $this->om()->get(PageRepositoryInterface::class);
        $page = $pages->save(
            $this->om()->create(PageInterface::class)
                ->setTitle('Sizes')->setIdentifier('sizes')->setContent('S, M')->setIsActive(false)->setStoreId([0])
        );
        $this->work();
        $run = $this->onlyRun($created);
        self::assertSame([(int) $page->getId(), 'complete'], [$run['entity'], $run['status']]);
        self::assertSame('Sizes (sizes)', $run['output']['message']);

        $pages->save($pages->getById($page->getId())->setContent('S, M, L'));
        $this->work();
        $pages->save($pages->getById($page->getId())->setIsActive(true)->setTitle('All sizes'));
        $this->work();
        self::assertSame(['skipped', 'complete'], array_column($this->runs($updated), 'status'));
        self::assertSame('All sizes (sizes)', $this->runs($updated)[1]['output']['message']);
        self::assertCount(1, $this->runs($created));
    }

    public function testAChangedBlockAndOneThatIsGone(): void
    {
        $updated = $this->workflow('cms.block.updated', 'cms_block', [
            ['flow.log', ['message' => '{{ trigger.title }}']],
        ]);
        $blocks = $this->om()->get(BlockRepositoryInterface::class);
        $block = $blocks->save(
            $this->om()->create(BlockInterface::class)
                ->setTitle('Banner')->setIdentifier('banner')->setContent('Sale')->setIsActive(true)->setStores([0])
        );
        $blocks->save($blocks->getById($block->getId())->setTitle('Banner 2'));
        $this->work();
        self::assertSame(['complete', ['complete']], $this->outcome($updated));
        self::assertSame('Banner 2', $this->onlyRun($updated)['output']['message']);

        $blocks->save($blocks->getById($block->getId())->setTitle('Banner 3'));
        $blocks->deleteById($block->getId());
        $this->work();
        self::assertCount(1, $this->runs($updated));
    }
}
