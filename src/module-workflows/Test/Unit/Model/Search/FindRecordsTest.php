<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Search;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\FindRecords;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Search\SearchConditionMeta;
use MageOS\Workflows\Model\Validation\Check\SearchCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Test\Unit\Stub\StubRecordSearch;
use MageOS\Workflows\Test\Unit\Stub\StubRecordSource;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

/**
 * The "Get data" step, its check when saving and its condition builder
 */
class FindRecordsTest extends TestCase
{
    private function action(StubRecordSearch $search): FindRecords
    {
        return new FindRecords($search, new StubRecordSource(), 'data.find_orders');
    }

    private function context(): ExecutionContext
    {
        $execution = new WorkflowExecutionStub('u', 1, 1);
        $execution->setWorkflowId(7);
        return new ExecutionContext($execution, []);
    }

    public function testFindsRecords(): void
    {
        $search = new StubRecordSearch([['entity_id' => 5], ['entity_id' => 3]]);
        $action = $this->action($search);

        $result = $action->execute($this->context(), ['sort' => 'total', 'direction' => 'asc', 'limit' => '20']);

        $this->assertSame(['items' => [['entity_id' => 5], ['entity_id' => 3]], 'count' => 2], $result->getOutput());
        $this->assertSame(['', 'total', false, 20, [70]], $search->lastSearch);
        $action->execute($this->context(), []);
        $this->assertSame(['', '', true, 10, [70]], $search->lastSearch);
        $this->assertSame('sales_order', $action->getRecordType());
        $this->assertArrayHasKey('email', $action->getRecordFields());
        $this->assertFalse(isset($action->getRecordFields()['note']), 'Only for conditions');
        $this->assertArrayHasKey('status_label', $action->getRecordFields());
        $fields = array_column($action->getConfigForm(), null, 'name');
        $this->assertFalse(in_array('status_label', array_column($fields['sort']['options'], 'value'), true));
        $this->assertSame('records', $fields['result']['default']);
        $this->assertSame('Magento_Sales::actions_view', $action->getAclResource());
    }

    public function testCountReadsNoRecordsOrExamplesAndUsesTheExactTotal(): void
    {
        $search = new StubRecordSearch([['entity_id' => 1]], true, 43210);
        $action = $this->action($search);
        $config = ['result' => 'count', 'conditions' => '{}', 'limit' => 1, 'sort' => 'total'];
        $this->assertSame([], $action->getExample($config));
        $this->assertSame(['count' => 43210], $action->execute($this->context(), $config)->getOutput());
        $this->assertSame(['{}', [70], true], $search->lastCount);
        $output = $action->simulate($this->context(), $config)->getOutput();
        $this->assertStringContainsString('43210 found. Count only.', $output['would']);
        $this->assertFalse(array_key_exists('items', $output));
        $this->assertSame([], $search->lastSearch);
        $this->assertTrue($action->execute($this->context(), ['result' => 'mistake'])->isFailure());

        $denied = new StubRecordSearch([], false);
        $this->assertTrue($this->action($denied)->simulate($this->context(), $config)->isFailure());
        $this->assertSame([], $denied->lastCount);
        $this->assertSame(['count' => 0], $this->action(new StubRecordSearch())
            ->execute($this->context(), $config)->getOutput());
    }

    public function testItSaysHowManyThereAreAboveTheMaximum(): void
    {
        $action = $this->action(new StubRecordSearch([['entity_id' => 5], ['entity_id' => 3]], true, 147));

        $output = $action->simulate($this->context(), ['limit' => 2])->getOutput();
        $this->assertCount(2, $output['items']);
        $this->assertSame(147, $output['count']);
        $this->assertStringContainsString('147 found, 2 used (the maximum)', $output['would']);
        $this->assertSame(2, $action->simulate($this->context(), ['limit' => 3])->getOutput()['count']);
    }

    public function testATestRunRespectsPermissions(): void
    {
        $this->assertSame(1, $this->action(new StubRecordSearch([['entity_id' => 5]]))
            ->simulate($this->context(), [])->getOutput()['count']);
        $this->assertTrue($this->action(new StubRecordSearch([['entity_id' => 5]], false))
            ->simulate($this->context(), [])->isFailure());
    }

    /**
     * @return string[]
     */
    private function findings(array $config, array $next = ['type' => 'stop']): array
    {
        $search = new StubRecordSearch();
        $definition = ['schema' => 5, 'entry' => 'a', 'steps' => [
            'a' => ['type' => 'action', 'action' => 'data.find_orders', 'config' => $config, 'next' => 'b'],
            'b' => $next + ($next['type'] === 'action' ? ['action' => 'notify.email'] : []),
        ]];
        $pool = new ActionPool(['data.find_orders' => $this->action($search)]);
        $messages = (new SearchCheck($pool, new SearchConditionMeta($pool), $search))->check(
            new ValidationSubject((string) json_encode($definition), null),
            new ValidationContext()
        );
        return array_map(static fn ($message): string => $message->getCode(), $messages);
    }

    public function testCountOnlyCannotFeedALoopOrAnEmailThatNeedsIndividualRecords(): void
    {
        $config = ['result' => 'count', 'limit' => 0];
        $this->assertSame([], $this->findings($config));
        $this->assertSame(['SEARCH_INVALID'], $this->findings(['result' => 'with_lines']));
        $this->assertSame(['SEARCH_INVALID'], $this->findings(['result' => 'typo']));
        $this->assertSame(['SEARCH_INVALID'], $this->findings($config + [
            'conditions' => '{"conditions":[{"attribute":"unknown","operator":"==","value":"1"}]}',
        ]));
        foreach ([
            ['type' => 'foreach', 'list' => 'steps.a.items'],
            ['type' => 'action', 'config' => ['body' => '{{ steps.a.first.email }} {{ steps.a.items | table }}']],
            ['type' => 'action', 'config' => ['body' => '{% for row in steps.a.items %}x{% endfor %}']],
            ['type' => 'branch', 'conditions_serialized' => '{"attribute":"steps.a.first.email"}'],
        ] as $step) {
            $this->assertSame(['SEARCH_LIST_REQUIRED'], $this->findings($config, $step), (string) json_encode($step));
            $this->assertSame([], $this->findings(['result' => 'records'], $step));
        }
        $this->assertSame([], $this->findings($config, [
            'type' => 'action', 'config' => ['body' => 'steps.a.items is a path. Total: {{ steps.a.count }}'],
        ]));
    }

    public function testSavingChecksTheSearch(): void
    {
        $tree = static fn (string $field, string $value): string => (string) json_encode(['conditions' => [
            ['attribute' => $field, 'operator' => '==', 'value' => $value],
        ]]);
        $this->assertSame([], $this->findings([]));
        $this->assertSame([], $this->findings(['conditions' => $tree('email', '{{ trigger.email }}'), 'limit' => 1000]));
        $this->assertSame([], $this->findings(['limit' => '{{ trigger.n }}']));
        $this->assertSame(['SEARCH_INVALID'], $this->findings(['conditions' => $tree('orders_count', '5')]));
        $this->assertSame(['SEARCH_INVALID'], $this->findings(['conditions' => $tree('total', 'many')]));
        $this->assertSame(['SEARCH_INVALID'], $this->findings(['conditions' => $tree('status_label', 'New')]));
        foreach ([1001, '0', '-1', '1.5', 'all'] as $limit) {
            $this->assertSame(['SEARCH_LIMIT'], $this->findings(['limit' => $limit]), (string) $limit);
        }
    }

    public function testTheConditionBuilderOffersWhatCanBeSearched(): void
    {
        $meta = new SearchConditionMeta(new ActionPool(['data.find_orders' => $this->action(new StubRecordSearch())]));
        $source = $meta->getSource('data.find_orders');
        $this->assertNull($meta->getSource('sales_order'));

        $root = $meta->getMetaForNode($source, 'search.group');
        $this->assertSame('combine', $root['kind']);
        $this->assertSame(
            array_map(
                static fn (string $code): string => 'search.field|' . $code,
                array_values(array_diff(array_keys($source->getFields()), ['status_label']))
            ),
            array_column($root['new_children'][0]['options'], 'value')
        );

        $leaf = $meta->getMetaForNode($source, 'search.field');
        $this->assertSame([['value' => 'new', 'label' => 'New']], $leaf['attributes']['status']['value_options']);
        $this->assertSame('numeric', $leaf['attributes']['total']['input_type']);
        $this->assertSame(
            ['total'],
            array_keys(array_filter($leaf['attributes'], static fn (array $field): bool => isset($field['kind'])))
        );
        $this->assertSame(['==', '!='], array_column($leaf['attributes']['guest']['operators'], 'value'));
        try {
            $meta->getMetaForNode($source, 'Magento\Rule\Model\Condition\Combine');
            $this->fail('Unknown node types must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('condition type', $e->getMessage());
        }
    }
}
