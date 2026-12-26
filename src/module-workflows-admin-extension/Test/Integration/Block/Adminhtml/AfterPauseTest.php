<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Test\Integration\Block\Adminhtml;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Framework\View\Element\UiComponentInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsAdminExtension\Block\Adminhtml\AfterPause;
use MageOS\WorkflowsAdminExtension\Block\Adminhtml\RecordRuns;
use MageOS\WorkflowsAdminExtension\Model\MissedOrders;
use PHPUnit\Framework\TestCase;

/**
 * What a shop owner sees after the holiday
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class AfterPauseTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private const BEFORE = 4241;
    private const DURING = 4242;

    protected function setUp(): void
    {
        foreach ([self::BEFORE => 6, self::DURING => 2] as $orderId => $hoursAgo) {
            $row = ['entity_id' => $orderId, 'created_at' => gmdate('Y-m-d H:i:s', time() - $hoursAgo * 3600)];
            $this->db()->insert($this->table('sales_order'), $row);
            $this->db()->insert($this->table('sales_order_grid'), $row);
        }
    }

    public function testSaysWhatCameInMeanwhileAndShowsIt(): void
    {
        $this->pause('-1 hour');
        $html = Bootstrap::getObjectManager()->get(LayoutInterface::class)->createBlock(AfterPause::class)
            ->setTemplate('MageOS_WorkflowsAdminExtension::after_pause.phtml')->toHtml();

        self::assertStringContainsString('1 order came in while they were paused.', $html);
        self::assertSame(1, preg_match('/%5B' . MissedOrders::FILTER . '%5D=(\d+)/', $html, $found));
        self::assertSame([self::DURING], $this->getOrders($found[1]));
        self::assertSame([], $this->getOrders('123'));
    }

    public function testSaysNothingDuringThePauseOrLongAfterIt(): void
    {
        foreach ([null, '-4 days'] as $end) {
            $this->pause($end);
            self::assertSame('', Bootstrap::getObjectManager()->create(AfterPause::class)
                ->setTemplate('MageOS_WorkflowsAdminExtension::after_pause.phtml')->toHtml());
        }
    }

    public function testTheOrderSaysThatItCameInDuringAPause(): void
    {
        $this->pause('-1 hour');

        self::assertStringContainsString('came in while all workflows were paused', $this->getNotice(self::DURING));
        self::assertSame('', $this->getNotice(self::BEFORE));
    }

    /**
     * @return int[] what the list of orders shows with this filter
     */
    private function getOrders(string $pause): array
    {
        $request = Bootstrap::getObjectManager()->get(RequestInterface::class);
        $request->setParam('filters', [MissedOrders::FILTER => $pause]);
        $list = Bootstrap::getObjectManager()->create(UiComponentFactory::class)->create('sales_order_grid');
        $prepare = static function (UiComponentInterface $component) use (&$prepare): void {
            array_map($prepare, $component->getChildComponents());
            $component->prepare();
        };
        $prepare($list);
        $request->setParam('filters', null);

        return array_map(
            'intval',
            array_column($list->getContext()->getDataProvider()->getData()['items'], 'entity_id')
        );
    }

    private function getNotice(int $orderId): string
    {
        Bootstrap::getObjectManager()->get(RequestInterface::class)->setParam('order_id', $orderId);

        return Bootstrap::getObjectManager()->create(RecordRuns::class, ['data' => [
            'entity_type' => 'sales_order',
            'id_param' => 'order_id',
        ]])->getPauseNotice();
    }

    private function pause(?string $end): void
    {
        $iso = static fn (string $time): string => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($time));
        Bootstrap::getObjectManager()->get(FlagManager::class)->saveFlag(PauseSwitch::FLAG, [
            'paused' => true,
            'by' => 'anna',
            'at' => $iso($end === '-4 days' ? '-5 days' : '-3 hours'),
            'until' => $end === null ? null : $iso($end),
        ]);
        Bootstrap::getObjectManager()->removeSharedInstance(PauseSwitch::class);
        Bootstrap::getObjectManager()->removeSharedInstance(MissedOrders::class);
    }
}
