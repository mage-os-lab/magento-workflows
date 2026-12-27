<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Lifecycle;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Lifecycle\WorkflowFields;
use MageOS\Workflows\Model\Rule\ConditionTypeResolver;
use MageOS\Workflows\Test\Unit\Stub\InMemoryWorkflows;
use MageOS\Workflows\Test\Unit\Stub\WorkflowStub;
use PHPUnit\Framework\TestCase;

class WorkflowFieldsTest extends TestCase
{
    public function testOnlyCompatibleChangesCanReachTheOtherSideOfAWait(): void
    {
        $steps = [
            'orders' => ['type' => 'foreach', 'list' => 'trigger.orders', 'body' => 'lines', 'next' => 'hold'],
            'lines' => ['type' => 'foreach', 'list' => 'item.lines', 'body' => 'note', 'next' => null],
            'note' => ['type' => 'action', 'action' => 'flow.log', 'config' => ['message' => 'line'], 'next' => null],
            'hold' => ['type' => 'delay', 'config' => ['duration' => 'P1D', 'follow_changes' => true], 'next' => null],
        ];
        $parse = static fn (array $nodes): Definition => Definition::fromArray([
            'schema' => 5, 'entry' => 'orders', 'steps' => $nodes,
        ]);
        $before = ['name' => 'Original', 'website_ids' => [1], 'trigger_ref' => 'orders.placed'];
        $original = $parse($steps);
        $steps['hold']['config'] = ['follow_changes' => true, 'duration' => 'P2D'];
        $steps['hold']['next'] = 'new';
        $steps['new'] = ['type' => 'stop'];
        $after = ['name' => 'New name'] + $before;
        $tail = $parse($steps);
        $this->assertTrue(WorkflowFields::sameBeforeDelay($before, $original, $after, $tail, 'hold'));
        foreach (['trigger_ref' => 'orders.paid', 'website_ids' => [2], 'aggregation' => 'other'] as $key => $value) {
            $this->assertFalse(WorkflowFields::sameBeforeDelay($before, $original, [$key => $value] + $after, $tail, 'hold'));
        }
        $steps['note']['config']['message'] = 'changed line';
        $this->assertFalse(WorkflowFields::sameBeforeDelay($before, $original, $after, $parse($steps), 'hold'));
    }

    public function testFieldsThatWerentPostedKeepTheirValueExceptTheWebsites(): void
    {
        $current = (new WorkflowFields(new ConditionTypeResolver()))->normalize([
            'name' => 'Old', 'loop_guard_depth' => '3', 'fan_out_relation' => 'order.customer', 'website_ids' => ['2'],
        ]);
        $fields = (new WorkflowFields(new ConditionTypeResolver()))->normalize(['name' => ' New ', 'form_key' => 'x', 'status' => '1'], $current);

        $this->assertSame(['New', 3, 'order.customer', []], [
            $fields['name'], $fields['loop_guard_depth'], $fields['fan_out_relation'], $fields['website_ids'],
        ]);
        $this->assertFalse(isset($fields['form_key']) || isset($fields['status']), 'Only workflow fields are kept');
    }

    public function testANameFitsIntoItsColumn(): void
    {
        $fields = (new WorkflowFields(new ConditionTypeResolver()))->normalize(['name' => str_repeat('ä', 300)]);
        $this->assertSame(255, mb_strlen($fields['name']));
    }

    public function testOldNamesOfConditionsAreReplaced(): void
    {
        $tree = static fn (string $type): string => (string) json_encode(['type' => $type]);
        $step = static fn (string $type): string => (string) json_encode(
            ['schema' => 5, 'entry' => 'b', 'steps' => ['b' => ['type' => 'branch', 'conditions_serialized' => $tree($type)]]]
        );
        $fields = (new WorkflowFields(new ConditionTypeResolver(['Old\Condition' => 'New\Condition'])))->normalize([
            'conditions_serialized' => $tree('Old\Condition'),
            'definition' => $step('Old\Condition'),
        ]);

        $this->assertSame($tree('New\Condition'), $fields['conditions_serialized']);
        $this->assertSame($step('New\Condition'), $fields['definition']);
    }

    public function testWaitsStoredBeforeSchema5KeepTheirMeaningInTheEditor(): void
    {
        $fields = new WorkflowFields(new ConditionTypeResolver());
        $definition = static fn (int $schema, string $config): string => '{"schema":' . $schema . ',"steps":{"w":{'
            . '"type":"delay","config":{"duration":"P3D","at":"09:00"' . $config . '}},"s":{"type":"stop","config":{}}},'
            . '"entry":"w"}';

        $this->assertSame(
            $definition(5, ',"full_days":true'),
            $fields->normalize(['definition' => $definition(4, '')])['definition']
        );
        $this->assertSame($definition(5, ''), $fields->normalize(['definition' => $definition(5, '')])['definition']);
        $this->assertSame(
            str_replace('P3D', 'PT3H', $definition(5, '')),
            $fields->normalize(['definition' => str_replace('P3D', 'PT3H', $definition(4, ''))])['definition']
        );
    }

    public function testADefinitionThatIsNoJsonIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new WorkflowFields(new ConditionTypeResolver()))->normalize(['definition' => '{oops']);
    }

    public function testWritingAndReadingGivesTheSameFields(): void
    {
        $fields = (new WorkflowFields(new ConditionTypeResolver()))->normalize([
            'name' => 'A', 'trigger_type' => 'event', 'trigger_ref' => 'sales.order.created',
            'entity_type' => 'sales_order', 'conditions_serialized' => '{"conditions":[]}',
            'definition' => '{"schema":5,"entry":"s","steps":{"s":{"type":"stop"}}}',
            'fan_out_relation' => 'order.customer', 'fan_out_cap' => '5', 'loop_guard_depth' => 2,
            'website_ids' => ['3', '1', '1'],
        ]);
        $workflow = new WorkflowStub(null);
        (new WorkflowFields(new ConditionTypeResolver()))->write($fields, $workflow);
        $read = (new WorkflowFields(new ConditionTypeResolver()))->read($workflow);

        $this->assertSame('{"relation":"order.customer","cap":5}', $workflow->getFanOut());
        $this->assertSame([1, 3], $read['website_ids']);
        $this->assertEquals(json_decode($fields['definition'], true), json_decode($read['definition'], true));
        unset($fields['definition'], $read['definition']);
        $this->assertSame($fields, $read);
    }

    public function testNoSelectedWebsiteMeansEveryWebsite(): void
    {
        $workflow = (new InMemoryWorkflows())->workflow();
        $workflow->setData('website_ids', ['0']);

        $this->assertSame([], $workflow->getWebsiteIds());
        $this->assertSame([2], (new WorkflowFields(new ConditionTypeResolver()))->normalize(['website_ids' => ['', '0', '2']])['website_ids']);
    }
}
