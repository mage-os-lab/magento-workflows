<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Test\Unit\Model;

use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Test\Unit\Stub\FakeTag;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsTags\Model\ScheduleTagFilter;
use MageOS\WorkflowsTags\Model\TagSearch;
use MageOS\WorkflowsTags\Plugin\AddTagsToSearch;
use MageOS\Workflows\Test\Unit\Stub\StubRecordSource;
use PHPUnit\Framework\TestCase;

class TagSearchTest extends TestCase
{
    public function testTurnsAConditionIntoSql(): void
    {
        $has = 'main.entity_id IN (SELECT entity_id FROM pre_mageos_tag_order WHERE tag_id IN '
            . '(SELECT tag_id FROM pre_mageos_tag WHERE name_key IN (%s)))';

        $this->assertSame(sprintf($has, "'vip', 'o\\'neil'"), $this->build('()', ['vip', "o'neil"]));
        $this->assertSame(sprintf($has, "'a'") . ' AND ' . sprintf($has, "'b'"), $this->build('{}', ['a', 'b']));
        $this->assertSame('NOT ' . sprintf($has, "'a', 'b'"), $this->build('!()', ['a', 'b']));
    }

    public function testASearchKnowsAndReturnsTheTags(): void
    {
        $tag = new FakeTag();
        $tag->links[3] = array_keys($tag->findOrCreate(['vip' => 'VIP', 'new' => 'New']));
        $plugin = new AddTagsToSearch(new TagSearch(), $tag);
        $source = new StubRecordSource();

        $field = $plugin->afterGetFields($source, [])['tags'];
        $this->assertSame(['()', '{}', '!()'], $field->getOperators());
        $this->assertTrue($field->isAddedLater);
        $this->assertFalse($field->isSortable());
        $this->assertSame(
            [3 => ['status' => 'new', 'tags' => 'VIP, New'], 4 => ['tags' => '']],
            $plugin->afterComplete($source, [3 => ['status' => 'new'], 4 => []])
        );
    }

    public function testRecordsWithoutTagsStayAsTheyAre(): void
    {
        $carts = new class extends StubRecordSource {
            public function getRecordType(): string
            {
                return 'quote';
            }
        };
        $plugin = new AddTagsToSearch(new TagSearch(), new FakeTag());

        $this->assertSame([], $plugin->afterGetFields($carts, []));
        $this->assertSame([3 => []], $plugin->afterComplete($carts, [3 => []]));
    }

    public function testAScheduleStartsWithTheTaggedRecords(): void
    {
        $connection = new class {
            public function quote(string $value): string
            {
                return "'$value'";
            }
        };
        $filter = new ScheduleTagFilter(new TagSearch(), new FakeResourceConnection($connection), 'product');

        $this->assertSame(
            'SELECT entity_id FROM mageos_tag_product WHERE entity_id IN (SELECT entity_id FROM mageos_tag_product '
            . "WHERE tag_id IN (SELECT tag_id FROM mageos_tag WHERE name_key IN ('sale')))",
            (string) $filter->getRecordIds('()', 'Sale')
        );
        $this->assertSame(null, $filter->getRecordIds('!()', 'Sale'));
        $this->assertSame(null, $filter->getRecordIds('()', ''));
    }

    /**
     * @param string[] $names
     */
    private function build(string $operator, array $names): string
    {
        return (new TagSearch())->getCondition(
            RecordType::Order,
            'main.entity_id',
            $operator,
            $names,
            static fn (string $value): string => "'" . addslashes($value) . "'",
            static fn (string $table): string => 'pre_' . $table
        );
    }
}
