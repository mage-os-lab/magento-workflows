<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Test\Unit\Stub;

use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\ResourceModel\Tag;

/**
 * Tags in memory. FakeConnection stores the links here.
 */
class FakeTag extends Tag
{
    /** @var array<int|string, array{0: int, 1: string}> key => ID and name */
    public array $tags = [];

    /** @var array<int, int[]> record ID => tag IDs */
    public array $links = [];

    public function __construct()
    {
    }

    public function find(array $names): array
    {
        return array_column(array_intersect_key($this->tags, $names), 1, 0);
    }

    public function findOrCreate(array $names): array
    {
        foreach ($names as $key => $name) {
            $this->tags[$key] ??= [count($this->tags) + 1, $name];
        }
        return $this->find($names);
    }

    public function getOfRecords(RecordType $type, array $recordIds): array
    {
        $names = array_column($this->tags, 1, 0);
        $found = [];
        foreach (array_intersect_key($this->links, array_flip($recordIds)) as $recordId => $tagIds) {
            $found[$recordId] = array_intersect_key($names, array_flip($tagIds));
        }
        return array_filter($found);
    }
}
