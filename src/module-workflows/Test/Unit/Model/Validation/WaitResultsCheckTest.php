<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Validation\Check\WaitResultsCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use PHPUnit\Framework\TestCase;

class WaitResultsCheckTest extends TestCase
{
    public function testTestingAndPublishingCatchEveryWayToReadAnEarlierResult(): void
    {
        $uses = [
            'message' => ['type' => 'action', 'action' => 'flow.log',
                'config' => ['message' => 'Orders {{ steps.old.count }} and {{ steps.old.first.sku }}']],
            'body' => ['type' => 'action', 'action' => 'mail',
                'config' => ['body' => '{% if steps.old.count %}{% for line in steps.old.items %}{% endfor %}{% endif %}']],
            'conditions' => ['type' => 'branch', 'conditions_serialized' => '{"conditions":[{"attribute":"steps.old.sum"}]}'],
            'inputs' => ['type' => 'action', 'action' => 'flow.run_code',
                'config' => ['inputs' => '{"count":"steps.old.count"}']],
            'list' => ['type' => 'foreach', 'list' => 'steps.old.items', 'body' => null, 'next' => null],
        ];
        foreach ($uses as $field => $use) {
            $graph = $this->graph($use);
            self::assertSame([], $this->messages($graph, false));
            foreach ([$this->messages($graph), $this->messages($graph, false, true)] as $errors) {
                self::assertCount(1, $errors);
                self::assertSame(WaitResultsCheck::CODE_EXPIRED, $errors[0]->getCode());
                self::assertSame('use', $errors[0]->getStepKey());
                self::assertSame($field, $errors[0]->getField());
            }
            $graph['steps']['wait']['config']['follow_changes'] = false;
            self::assertSame([], $this->messages($graph));
        }
    }

    public function testScriptsAndQuotedExamplesAreLiteralButReportAndListTotalsExpire(): void
    {
        $graph = $this->graph(['type' => 'action', 'action' => 'flow.run_code',
            'config' => ['inputs' => '{"id":"trigger.id"}', 'code' => 'return "{{ steps.old.sum }}";']]);
        self::assertSame([], $this->messages($graph));
        $graph['steps']['use'] = ['type' => 'action', 'action' => 'flow.log',
            'config' => ['message' => 'Use steps.old.sum or {{ trigger.name | default: "steps.old.sum" }}']];
        self::assertSame([], $this->messages($graph));
        $graph['steps']['use']['config']['message'] = '{{ steps.old.sum }}';
        foreach (['flow.sum', 'flow.count', 'data.sales_report', 'data.product_visits'] as $action) {
            $graph['steps']['old']['action'] = $action;
            self::assertCount(1, $this->messages($graph));
        }
        $graph['steps']['old']['action'] = 'flow.log';
        self::assertSame([], $this->messages($graph));
    }

    public function testResultsExpireOnlyOnPathsThatCarryThemAcrossAWait(): void
    {
        $graph = $this->graph(['type' => 'stop']);
        $steps = &$graph['steps'];
        $steps['old']['next'] = 'split';
        $steps['split'] = ['type' => 'branch', 'conditions_serialized' => null, 'on_true' => 'wait', 'on_false' => 'right'];
        $steps['right'] = ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'use'];
        $steps['wait']['next'] = 'fresh';
        $steps['fresh'] = ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'use'];
        $definition = Definition::fromArray($graph);
        self::assertSame([], $definition->getExpiredResults('right'));
        self::assertSame([], $definition->getExpiredResults('wait'));
        self::assertSame(['old' => true], $definition->getExpiredResults('fresh'));
        self::assertSame(['old' => true], $definition->getExpiredResults('use'));
    }

    /**
     * @param array<string, mixed> $use
     * @return array<string, mixed>
     */
    private function graph(array $use): array
    {
        return ['schema' => 5, 'entry' => 'old', 'steps' => [
            'old' => ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'wait'],
            'wait' => ['type' => 'delay', 'config' => ['duration' => 'P1D', 'follow_changes' => true], 'next' => 'use'],
            'use' => $use,
        ]];
    }

    /**
     * @param array<string, mixed> $graph
     * @return \MageOS\Workflows\Api\Data\ValidationMessageInterface[]
     */
    private function messages(array $graph, bool $enabled = true, bool $dry = false): array
    {
        return (new WaitResultsCheck())->check(
            new ValidationSubject(json_encode($graph, JSON_THROW_ON_ERROR), enabled: $enabled),
            new ValidationContext(dryRun: $dry)
        );
    }
}
