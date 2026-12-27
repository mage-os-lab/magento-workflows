<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Lifecycle;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Lifecycle\VersionSummary;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\VersionSummaryFactory;
use PHPUnit\Framework\TestCase;

class VersionSummaryTest extends TestCase
{
    private const REQUEST = [
        'type' => 'action', 'action' => 'http', 'config' => ['url' => 'https://a.test', 'method' => 'GET'],
        'next' => null,
    ];

    public function testNamesTheStepAndItsChangedFields(): void
    {
        $after = ['config' => ['url' => 'https://b.test', 'method' => 'POST', 'body' => '']] + self::REQUEST;

        $this->assertSame([[
            'part' => 'step',
            'step' => 'Send HTTP Request',
            'step_key' => 's1',
            'fields' => ['Address', 'Method'],
            'kind' => 'changed',
            'values' => [
                ['field' => 'Address', 'from' => 'https://a.test', 'to' => 'https://b.test'],
                ['field' => 'Method', 'from' => 'GET', 'to' => 'POST'],
            ],
        ]], $this->compare(['s1' => self::REQUEST], ['s1' => $after]));
        $this->assertSame(
            'Send HTTP Request: Address, Method',
            $this->summary()->describe($this->fields(['s1' => self::REQUEST]), $this->fields(['s1' => $after]))
        );
    }

    public function testNewAndRemovedStepsDontCountAsChangesOfTheirNeighbours(): void
    {
        $before = ['s1' => ['next' => 's2'] + self::REQUEST, 's2' => ['type' => 'delay', 'config' => []]];
        $after = ['s1' => ['next' => 's3'] + self::REQUEST, 's3' => ['type' => 'stop']];

        $changes = $this->compare($before, $after, ['s3' => ['title' => ' Enough ']]);

        $this->assertSame([['Enough', 'added'], ['Wait', 'removed']], array_map(
            static fn (array $change): array => [$change['step'], $change['kind']],
            $changes
        ));
    }

    public function testPathsConditionsAndOwnNames(): void
    {
        $switch = static fn (string $value, ?string $next): array => ['type' => 'switch', 'cases' => [[
            'key' => 'a',
            'conditions_serialized' => '{"attribute":"total","value":' . $value . '}',
            'next' => $next,
        ]], 'default' => null];
        $steps = ['s1' => self::REQUEST, 's2' => $switch('5', null)];

        $this->assertSame([], $this->compare($steps, ['s2' => $switch('"5"', null)] + $steps), 'the same number');
        $this->assertSame(
            [['Paths']],
            array_column($this->compare($steps, ['s2' => $switch('6', null)] + $steps), 'fields')
        );
        $this->assertSame(
            [['What comes next']],
            array_column($this->compare($steps, ['s2' => $switch('5', 's1')] + $steps), 'fields')
        );
        $this->assertSame(
            [['Ask the shop', ['Own name for this step']]],
            array_map(
                static fn (array $change): array => [$change['step'], $change['fields']],
                $this->compare($steps, $steps, ['s1' => ['title' => 'Ask the shop']])
            )
        );
    }

    public function testValuesAreWrittenAsPeopleKnowThem(): void
    {
        $values = function (array $old, array $new): array {
            $changes = $this->compare(
                ['s1' => ['config' => $old] + self::REQUEST],
                ['s1' => ['config' => $new] + self::REQUEST]
            );
            return array_map('array_values', $changes[0]['values']);
        };
        $this->assertSame([['Sign in', '', 'With a password']], $values([], ['auth' => 'basic']));
        $this->assertSame([['Allow http', 'No', 'Yes']], $values(['allow_http' => false], ['allow_http' => true]));
        $this->assertSame(
            [['Text', 'Hello [Increment id]', 'Bye [Increment id]']],
            $values(['body' => 'Hello {{ trigger.increment_id }}'], ['body' => 'Bye {{ trigger.increment_id | upper }}'])
        );
        $long = str_repeat('The same words again and again. ', 10);
        $this->assertSame(
            [['Text', '…e same words again and again. Old', '…e same words again and again. New']],
            $values(['body' => $long . 'Old'], ['body' => $long . 'New'])
        );
        $wait = static fn (string $time): array => ['s1' => ['type' => 'delay', 'config' => ['duration' => $time]]];
        $this->assertSame(
            [['field' => 'How long', 'from' => '1 hour', 'to' => '2 days']],
            $this->compare($wait('PT1H'), $wait('P2D'))[0]['values']
        );
    }

    public function testOnlyTheConditionsThatDifferAreListed(): void
    {
        $tree = static fn (array ...$leaves): string => (string) json_encode(['conditions' => array_map(
            static fn (array $leaf): array => array_combine(['attribute', 'operator', 'value'], $leaf),
            $leaves
        )]);
        $branch = static fn (string $conditions): array =>
            ['s1' => ['type' => 'branch', 'conditions_serialized' => $conditions]];

        $this->assertSame([
            ['field' => 'Conditions', 'from' => 'total > 1000', 'to' => 'total > 1500'],
            ['field' => 'Conditions', 'from' => 'qty > 1', 'to' => ''],
            ['field' => 'Conditions', 'from' => '', 'to' => 'group empty'],
        ], $this->compare(
            $branch($tree(['country', '==', 'DE'], ['total', '>', '1000'], ['qty', '>', '1'])),
            $branch($tree(['total', '>', '1500'], ['country', '==', 'DE'], ['group', 'empty', 'x']))
        )[0]['values']);
        $this->assertSame(
            [['field' => 'Conditions', 'from' => 'country == Germany', 'to' => 'country != Germany']],
            $this->compare($branch($tree(['country', '==', 'DE'])), $branch($tree(['country', '!=', 'DE'])))[0]['values']
        );
    }

    public function testPathsAndTheStart(): void
    {
        $switch = static fn (array ...$cases): array => ['s1' => ['type' => 'switch', 'cases' => $cases, 'default' => null]];
        $this->assertSame([
            ['field' => 'Paths', 'from' => 'happy', 'to' => 'Glückliche Kunden'],
            ['field' => 'Paths', 'from' => '', 'to' => 'Path 2'],
        ], $this->compare(
            $switch(['key' => 'happy']),
            $switch(['key' => 'happy', 'label' => 'Glückliche Kunden'], ['key' => 'path_2'])
        )[0]['values']);

        $start = fn (string $event, array $config): array => [
            'trigger_ref' => $event,
            'definition' => json_encode(['steps' => [], 'trigger_config' => $config]),
        ] + $this->fields([]);
        $this->assertSame([
            ['field' => 'What starts it', 'from' => 'Order Created', 'to' => 'Cart Abandoned'],
            ['field' => 'Hours', 'from' => '', 'to' => '3'],
        ], $this->summary()->getChanges($start('sales.order.created', []), $start('quote.abandoned', ['hours' => 3]))[0]['values']);
    }

    public function testMovedStepsAreNoChange(): void
    {
        $before = $this->fields(['s1' => self::REQUEST]);
        $after = $this->fields(['s1' => self::REQUEST], ['s1' => ['x' => 100, 'y' => 20]]);

        $this->assertSame([], $this->summary()->getChanges($before, $after));
        $this->assertSame('Only the layout or notes changed', $this->summary()->describe($before, $after));
    }

    public function testALongListIsCut(): void
    {
        $steps = array_fill_keys(['a', 'b', 'c', 'd', 'e', 'f'], ['type' => 'stop']);

        $this->assertStringContainsString(
            '; Stop here added and 2 more',
            $this->summary()->describe($this->fields([]), $this->fields($steps))
        );
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param array<string, mixed> $nodes
     * @return array<int, array<string, mixed>>
     */
    private function compare(array $before, array $after, array $nodes = []): array
    {
        return $this->summary()->getChanges($this->fields($before), $this->fields($after, $nodes));
    }

    /**
     * @param array<string, mixed> $steps
     * @param array<string, mixed> $nodes
     * @return array<string, mixed>
     */
    private function fields(array $steps, array $nodes = []): array
    {
        return [
            'name' => 'Test',
            'trigger_type' => 'event',
            'trigger_ref' => 'sales.order.created',
            'entity_type' => 'sales_order',
            'conditions_serialized' => '',
            'definition' => json_encode(['steps' => $steps, 'entry' => 's1', 'ui' => ['nodes' => $nodes]]),
            'website_ids' => [],
            'fan_out_relation' => '',
            'fan_out_cap' => '',
            'loop_guard_depth' => 1,
        ];
    }

    private function summary(): VersionSummary
    {
        return VersionSummaryFactory::create(new ActionPool(['http' => new StubAction(
            'http',
            'Send HTTP Request',
            configForm: [
                ['name' => 'url', 'label' => 'Address'],
                ['name' => 'method', 'label' => 'Method'],
                ['name' => 'auth', 'label' => 'Sign in', 'options' => [['value' => 'basic', 'label' => 'With a password']]],
                ['name' => 'allow_http', 'label' => 'Allow http', 'type' => 'boolean'],
                ['name' => 'body', 'label' => 'Text'],
            ]
        )]));
    }
}
