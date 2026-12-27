<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use MageOS\Workflows\Api\ConfiguredRecordsInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Text\Parser;
use MageOS\Workflows\Model\Validation\Check\ResultFieldsCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;

class ResultFieldsCheckTest extends TestCase
{
    private function check(array $consumer, bool $enabled = true, bool $test = false): array
    {
        $report = new class ('data.report', 'Monthly orders') extends StubAction implements ConfiguredRecordsInterface {
            public function getRecordType(): string
            {
                return '';
            }

            public function getOutputFields(): array
            {
                return ['items' => 'Rows'];
            }

            public function getRecordFields(): array
            {
                return ['orders' => 'Orders', 'total_sales' => 'Revenue'];
            }

            public function getConfiguredRecordFields(array $config): array
            {
                return ['orders' => 'Orders'];
            }
        };
        $pool = new ActionPool(['data.report' => $report]);
        $check = new ResultFieldsCheck($pool, new StepNames($pool, new StubTriggerRegistry()), new Parser());
        $graph = ['schema' => 5, 'entry' => 'read', 'steps' => [
            'read' => ['type' => 'action', 'action' => 'data.report', 'next' => 'outer'],
            'outer' => ['type' => 'foreach', 'list' => 'steps.read.items', 'body' => 'row', 'next' => 'end'],
            'row' => ['type' => 'action', 'action' => 'flow.log', 'next' => 'inner'],
            'inner' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'child', 'next' => null],
            'child' => ['type' => 'action', 'action' => 'flow.log', 'next' => null],
            'end' => ['type' => 'action', 'action' => 'flow.log', 'next' => null],
        ]];
        foreach ($consumer as $key => $changes) {
            $graph['steps'][$key] = $changes + $graph['steps'][$key];
        }
        return $check->check(
            new ValidationSubject(json_encode($graph, JSON_THROW_ON_ERROR), enabled: $enabled),
            new ValidationContext(dryRun: $test)
        );
    }

    public function testRemovedColumnsAreReportedAtEachSettingThatStillUsesThem(): void
    {
        $steps = [
            'row' => ['config' => ['message' => '{{ item.total_sales | money }}']],
            'child' => ['config' => ['message' => '{{ loop.parent.total_sales }}']],
            'end' => ['action' => 'flow.sum', 'config' => ['list' => 'steps.read.items', 'field' => 'total_sales']],
        ];
        self::assertSame([], $this->check($steps, false));
        foreach ([$this->check($steps), $this->check($steps, false, true)] as $errors) {
            self::assertSame(['row', 'child', 'end'], array_map(fn ($m) => $m->getStepKey(), $errors));
            self::assertSame(['message', 'message', 'field'], array_map(fn ($m) => $m->getField(), $errors));
            self::assertStringContainsString('total_sales', $errors[0]->getMessage());
            self::assertStringContainsString('Monthly orders', $errors[0]->getMessage());
        }
    }

    public function testFirstIndexedAndLocalRowsFiltersAndMappedInputs(): void
    {
        foreach ([
            ['config' => ['message' => '{{ steps.read.first.total_sales }}']],
            ['config' => ['message' => '{{ steps.read.items[17].total_sales | money }}']],
            ['config' => ['message' => '{{ trigger.note | default: steps.read.first.total_sales }}']],
            ['config' => ['message' => '{% for line in steps.read.items %}{{ line.total_sales }}{% endfor %}']],
            ['config' => ['message' => '{% if steps.read.first.total_sales > 0 %}OK{% endif %}']],
            ['conditions_serialized' => '{"conditions":[{"attribute":"steps.read.first.total_sales"}]}'],
            ['action' => 'flow.run_code', 'config' => ['inputs' => '{"amount":"steps.read.first.total_sales"}']],
        ] as $use) {
            self::assertCount(1, $this->check(['end' => $use]));
        }
    }

    public function testFieldsFromOtherRecordsQuotedTextAndScriptSourceAreLeftAlone(): void
    {
        $message = <<<'TEXT'
{{ item.orders }} {{ steps.read.items[0].orders }} {{ steps.read.first.orders }}
{{ item.orders | default: "steps.read.first.total_sales" }}
{% for item in trigger.items %}{{ item.total_sales }}{% endfor %}
{% for row in steps.read.items %}{{ row.orders }}{% endfor %}
TEXT;
        self::assertSame([], $this->check([
            'row' => ['config' => ['message' => $message]],
            'child' => ['config' => ['message' => '{{ item.total_sales }} {{ loop.parent.orders }}']],
            'end' => ['action' => 'flow.run_code', 'config' => [
                'inputs' => '{"count":"steps.read.first.orders"}', 'code' => 'return "{{ steps.read.first.total_sales }}";',
            ]],
        ]));
    }
}
