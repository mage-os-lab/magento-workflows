<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Rule;

use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\ObjectManagerInterface;
use MageOS\Workflows\Model\Rule\Hydrator\CollectionRecordSource;
use PHPUnit\Framework\TestCase;

class CollectionRecordSourceTest extends TestCase
{
    /** @var object collection fake with [page_id => data] */
    private object $collection;

    private function source(array $records): CollectionRecordSource
    {
        $this->collection = new class ($records) extends \ArrayIterator {
            public array $calls = [];

            public function __construct(private array $records)
            {
                parent::__construct();
            }

            public function addAttributeToSelect(string $attribute): self
            {
                $this->calls[] = $attribute;
                return $this;
            }

            public function addFieldToFilter(string $field, string $value): \Iterator
            {
                return new \ArrayIterator(array_filter(
                    $this->records,
                    static fn (DataObject $record): bool => $record->getData($field) === $value
                ));
            }

            public function setOrder(string $field, string $direction): self
            {
                $this->calls[] = $field . ' ' . $direction;
                return $this;
            }

            public function setPageSize(int $size): \Iterator
            {
                return new \ArrayIterator(array_slice($this->records, 0, $size));
            }
        };
        $objectManager = new class ($this->collection) implements ObjectManagerInterface {
            public function __construct(private readonly object $collection)
            {
            }

            public function create($type, array $arguments = [])
            {
                return $this->collection;
            }

            public function get($type)
            {
                return $this->collection;
            }

            public function configure(array $configuration)
            {
            }
        };
        $dataObjectFactory = new class extends DataObjectFactory {
            public function __construct()
            {
            }

            public function create(array $arguments = []): DataObject
            {
                return new DataObject($arguments['data'] ?? []);
            }
        };

        return new CollectionRecordSource(
            $dataObjectFactory,
            $objectManager,
            'cms_page',
            'PageCollection',
            'page_id',
            'title'
        );
    }

    public function testLoadsTheRecordWithoutObjects(): void
    {
        $source = $this->source([
            new DataObject(['page_id' => '7', 'title' => 'About us', 'stores' => [0], 'parent' => new \stdClass()]),
        ]);

        $this->assertSame(
            ['entity_id' => 7, 'page_id' => '7', 'title' => 'About us', 'stores' => [0]],
            $source->hydrate(7)->getData()
        );
        $this->assertSame(['*'], $this->collection->calls);
        $this->assertNull($source->hydrate(8));
    }

    public function testListsTheNewestRecords(): void
    {
        $source = $this->source([
            new DataObject(['page_id' => '9', 'title' => 'Imprint']),
            new DataObject(['page_id' => '7', 'title' => 'About us']),
        ]);

        $this->assertSame('cms_page', $source->getEntityType());
        $this->assertSame([['id' => 9, 'label' => 'Imprint']], $source->getRecent(1));
        $this->assertSame('page_id DESC', $this->collection->calls[1]);
    }
}
