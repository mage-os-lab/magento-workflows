<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Test\Unit\Observer;

use MageOS\WorkflowsScheduler\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsTags\Observer\PublishTagChangesObserver;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingLogger;
use Magento\Framework\Event\Observer;
use MageOS\Workflows\Model\Engine\ChainGuard;
use PHPUnit\Framework\TestCase;

class PublishTagChangesObserverTest extends TestCase
{
    public function testOneEventPerRecordAndTag(): void
    {
        $publisher = new RecordingEventPublisher();
        $this->notify($publisher, ['type' => 'order', 'added' => [4 => ['VIP', 'New'], 5 => ['VIP']], 'removed' => []]);

        $this->assertSame(
            [
                ['sales.order.tag_added', 4, 2, 'VIP'],
                ['sales.order.tag_added', 4, 2, 'New'],
                ['sales.order.tag_added', 5, 0, 'VIP'],
            ],
            array_map(static fn (array $one): array => [
                $one['event'], $one['data']['entity_id'], $one['data']['store_id'], $one['data']['tag'],
            ], $publisher->published)
        );
        // Otherwise the publisher would drop a tag that is added again within a minute
        $data = array_column($publisher->published, 'data');
        $this->assertSame(3, count(array_unique(array_column($data, 'event_id'))));
        // Otherwise a workflow would hear only of the first tag that a step adds
        $this->assertSame(['VIP', 'New', 'VIP'], array_column($data, ChainGuard::KEY_PART));
    }

    public function testEveryKindOfRecordHasItsOwnEvents(): void
    {
        $publisher = new RecordingEventPublisher();
        $this->notify($publisher, ['type' => 'customer', 'added' => [4 => ['a']], 'removed' => [4 => ['b']]]);
        $this->notify($publisher, ['type' => 'product', 'added' => [], 'removed' => [8 => ['c']]]);

        $this->assertSame(
            ['customer.tag_added', 'customer.tag_removed', 'catalog.product.tag_removed'],
            array_column($publisher->published, 'event')
        );
    }

    public function testAFailureDoesntReachWhoeverChangedTheTag(): void
    {
        $logger = new RecordingLogger();
        $publisher = new RecordingEventPublisher(new \RuntimeException('Queue is down'));
        $this->notify($publisher, ['type' => 'order', 'added' => [4 => ['a']], 'removed' => [4 => ['b']]], $logger);

        $this->assertSame(2, count($logger->records));
        $this->assertStringContainsString('Queue is down', $logger->allMessages());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function notify(RecordingEventPublisher $publisher, array $data, ?RecordingLogger $logger = null): void
    {
        $connection = new class {
            public function __call(string $method, array $arguments): self
            {
                return $this;
            }

            /** @return array<int, string> */
            public function fetchPairs(): array
            {
                return [4 => '2'];
            }
        };
        (new PublishTagChangesObserver($publisher, new FakeResourceConnection($connection), $logger ?? new RecordingLogger()))
            ->execute(new Observer($data));
    }
}
