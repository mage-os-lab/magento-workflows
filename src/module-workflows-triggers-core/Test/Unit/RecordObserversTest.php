<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Test\Unit;

use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Model\AbstractModel;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Test\Unit\Stub\StubHydrationProvider;
use MageOS\Workflows\Test\Unit\Stub\StubRecordAccess;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\WorkflowsTriggersCore\Observer\RecordCreatedObserver;
use MageOS\WorkflowsTriggersCore\Observer\RecordDeletedObserver;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class RecordObserversTest extends TestCase
{
    private function event(?int $id, bool $isNew): Observer
    {
        $record = new class extends AbstractModel {
            public ?int $id = null;

            public function __construct()
            {
            }

            public function getId()
            {
                return $this->id;
            }
        };
        $record->id = $id;
        $record->isObjectNew($isNew);
        return new Observer(['event' => new Event(['data_object' => $record])]);
    }

    public function testOnlyNewRecordsAreCreated(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new RecordCreatedObserver($publisher, 'catalog.category.created');

        $observer->execute($this->event(5, false));
        $observer->execute($this->event(null, true));
        $observer->execute($this->event(5, true));

        $this->assertSame(
            [['event' => 'catalog.category.created', 'data' => ['entity_id' => 5]]],
            $publisher->published
        );
    }

    public function testDeletedRecordTakesItsDataAlong(): void
    {
        $category = new DataObject([
            'entity_id' => 5,
            'name' => 'Bags',
            'path_ids' => [1, 2, 5],
            'url_model' => new \stdClass(),
            'password_hash' => 'secret',
        ]);
        $publisher = new RecordingEventPublisher();
        $observer = new RecordDeletedObserver(
            $publisher,
            new TriggerPayload(
                new StubTriggerRegistry(),
                new StubHydrationProvider(['catalog_category:5' => $category]),
                new StubRecordAccess()
            ),
            'catalog.category.deleted',
            'catalog_category'
        );

        $observer->execute($this->event(5, false));
        $observer->execute($this->event(null, false));

        $this->assertSame([[
            'event' => 'catalog.category.deleted',
            'data' => ['entity_id' => 5, 'is_deleted' => true, 'name' => 'Bags', 'path_ids' => [1, 2, 5]],
        ]], $publisher->published);
    }
}
