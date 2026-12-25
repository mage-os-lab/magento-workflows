<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Test\Unit\Model;

use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\TagWriter;
use MageOS\Tags\Test\Unit\Stub\FakeConnection;
use MageOS\Tags\Test\Unit\Stub\FakeEventManager;
use MageOS\Tags\Test\Unit\Stub\FakeTag;
use PHPUnit\Framework\TestCase;

class TagWriterTest extends TestCase
{
    private FakeTag $tag;
    private FakeConnection $connection;
    private FakeEventManager $events;
    private TagWriter $writer;

    public function setUp(): void
    {
        $this->tag = new FakeTag();
        $this->connection = new FakeConnection($this->tag, [1, 2, 3]);
        $this->events = new FakeEventManager();
        $this->writer = new TagWriter($this->connection, $this->tag, $this->events);
    }

    public function testReportsOnlyWhatReallyChanged(): void
    {
        $this->writer->change(RecordType::Order, [1], ['vip' => 'VIP']);
        $result = $this->writer->change(RecordType::Order, [2, 1, 2, 9], ['vip' => 'vip']);

        $this->assertSame(['changed' => [2], 'missing' => [9], 'full' => []], $result);
        $this->assertSame([
            ['mageos_tags_changed', ['type' => 'order', 'added' => [1 => ['VIP']], 'removed' => []]],
            ['mageos_tags_changed', ['type' => 'order', 'added' => [2 => ['VIP']], 'removed' => []]],
        ], $this->events->events);

        $this->writer->change(RecordType::Order, [1, 2], ['vip' => 'Vip']);
        $this->assertSame(2, count($this->events->events));
    }

    public function testRemovesAndReplaces(): void
    {
        $this->writer->change(RecordType::Customer, [1], ['a' => 'A', 'b' => 'B', 'c' => 'C']);
        $this->writer->change(RecordType::Customer, [1], [], ['a' => 'a', 'unknown' => 'unknown']);
        $this->assertSame([1 => ['A']], $this->events->events[1][1]['removed']);

        $this->writer->change(RecordType::Customer, [1], ['c' => 'C', 'd' => 'D'], null);
        $this->assertSame([1 => ['D']], $this->events->events[2][1]['added']);
        $this->assertSame([1 => ['B']], $this->events->events[2][1]['removed']);
        $this->assertSame(['C', 'D'], array_values($this->tag->getOfRecords(RecordType::Customer, [1])[1]));

        // The same tag in both lists stays
        $this->writer->change(RecordType::Customer, [1], ['c' => 'C'], ['c' => 'C']);
        $this->assertSame(3, count($this->events->events));
    }

    public function testAFullRecordStaysAsItIs(): void
    {
        $many = array_combine(range(1001, 1000 + TagWriter::MAX_TAGS), range(1001, 1000 + TagWriter::MAX_TAGS));
        $this->writer->change(RecordType::Order, [1], array_map('strval', $many));
        $result = $this->writer->change(RecordType::Order, [1, 2], ['x' => 'X']);
        $this->assertSame(['changed' => [2], 'missing' => [], 'full' => [1]], $result);

        $tags = count($this->tag->tags);
        $this->assertSame(
            [3],
            $this->writer->change(RecordType::Order, [3], array_map('strval', $many) + ['x' => 'X'])['full']
        );
        $this->assertSame($tags, count($this->tag->tags));
    }

    public function testATagThatNoRecordTakesIsNotCreated(): void
    {
        $many = array_combine(range(1001, 1000 + TagWriter::MAX_TAGS), range(1001, 1000 + TagWriter::MAX_TAGS));
        $many = array_map('strval', $many);
        $this->writer->change(RecordType::Order, [1], array_diff_key($many, [1001 => true]));

        $two = [1001 => '1001', 'x' => 'X'];
        $this->assertSame([1], $this->writer->change(RecordType::Order, [1], $two)['full']);
        $this->assertSame([9], $this->writer->change(RecordType::Order, [9], $two)['missing']);
        $this->assertSame(TagWriter::MAX_TAGS - 1, count($this->tag->tags));

        // One leaves, so there is room for two
        $this->assertSame([1], $this->writer->change(RecordType::Order, [1], $two, [1002 => '1002'])['changed']);
        $this->assertSame(TagWriter::MAX_TAGS + 1, count($this->tag->tags));
    }

    public function testAnErrorChangesNothingAndTellsNobody(): void
    {
        $this->connection->isBroken = true;
        try {
            $this->writer->change(RecordType::Product, [1], ['vip' => 'VIP']);
            $this->fail('The error got lost');
        } catch (\RuntimeException) {
            $this->assertSame(['begin', 'lock catalog_product_entity', 'rollback'], $this->connection->log);
            $this->assertSame([], $this->events->events);
        }
    }
}
