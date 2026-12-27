<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Execution;

use MageOS\Workflows\Model\Execution\RunAccess;
use MageOS\Workflows\Model\Execution\RunSummary;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One line says what happened in a run, or why nothing did
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 * @magentoAppIsolation enabled
 */
class RunSummaryTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private const MAIL = ['notify.email', ['to' => 'anna@example.com', 'subject' => 'A big order', 'body' => 'x']];

    /**
     * @param array<string, array{0: string, 1?: array<string, mixed>}> $actions
     * @param array{level: string, text: string} $expected
     */
    #[DataProvider('runs')]
    public function testSaysWhatHappened(array $actions, array $expected): void
    {
        self::assertSame($expected, $this->summarize($this->execute($this->chain($actions))));
    }

    /**
     * @return array<string, array{array<string, array{0: string, 1?: array<string, mixed>}>, array<string, string>}>
     */
    public static function runs(): array
    {
        return [
            'done' => [
                ['hold' => ['order.hold'], 'mail' => self::MAIL],
                ['level' => 'done', 'text' => 'Put on hold, Email to anna@example.com: A big order'],
            ],
            'already so' => [
                ['release' => ['order.unhold']],
                ['level' => 'nothing', 'text' => 'Release Order from Hold: Order 100000001 isn\'t on hold (status: Processing)'],
            ],
            'one of two' => [
                ['release' => ['order.unhold'], 'mail' => self::MAIL],
                ['level' => 'done', 'text' => 'Email to anna@example.com: A big order. '
                    . 'Nothing to do: Release Order from Hold: Order 100000001 isn\'t on hold (status: Processing)'],
            ],
            'a step that failed' => [
                ['mail' => ['notify.email', ['to' => '{{ trigger.increment_id }}', 'subject' => 'x', 'body' => 'x']]],
                ['level' => 'problem', 'text' => 'Send Email: "100000001" is not an email address.'],
            ],
            'helpers are no result' => [
                ['save' => ['flow.set_variable', ['name' => 'a', 'value' => '1']]],
                ['level' => 'nothing', 'text' => 'There was nothing to do.'],
            ],
        ];
    }

    public function testNamesTheConditionWhenAnEmptyPathEndsTheRun(): void
    {
        $steps = [
            'big' => [
                'type' => 'branch',
                'conditions_serialized' => $this->orderCondition('grand_total', '>', '300'),
                'on_true' => 'hold',
                'on_false' => null,
            ],
        ] + $this->chain(['hold' => ['order.hold']]);
        $id = $this->execute($steps);

        self::assertSame(
            ['level' => 'nothing', 'text' => 'Didn\'t match: Order Total is more than $300.00 (it was $100.00)'],
            $this->summarize($id)
        );

        $access = $this->createStub(RunAccess::class);
        $access->method('findHidden')->willReturn([$id]);
        $summary = $this->om()->create(RunSummary::class, ['runAccess' => $access]);
        self::assertSame(
            ['level' => 'nothing', 'text' => 'There was nothing to do.'],
            $summary->get([$id])[$id],
            'Somebody who may not see the order gets no values'
        );
    }

    public function testAListOfRunsTakesAsManyQueriesAsOneRun(): void
    {
        $ids = [];
        foreach (range(1, 4) as $ignored) {
            $ids[] = $this->execute($this->chain(['release' => ['order.unhold'], 'mail' => self::MAIL]));
        }

        self::assertSame($this->countQueries([$ids[0]]), $this->countQueries($ids));
    }

    /**
     * @param int[] $ids
     */
    private function countQueries(array $ids): int
    {
        $summary = $this->om()->get(RunSummary::class);
        $summary->get($ids); // tables are described once
        $profiler = $this->db()->getProfiler();
        $before = $profiler->getTotalNumQueries();
        $isEnabled = $profiler->getEnabled();
        $profiler->setEnabled(true);
        self::assertCount(count($ids), $summary->get($ids));
        $profiler->setEnabled($isEnabled);

        return $profiler->getTotalNumQueries() - $before;
    }

    /**
     * @return array{level: string, text: string}
     */
    private function summarize(int $id): array
    {
        return $this->om()->get(RunSummary::class)->get([$id])[$id];
    }

    /**
     * @param array<string, array<string, mixed>> $steps
     */
    private function execute(array $steps): int
    {
        $workflow = $this->createWorkflow(
            ['definition' => ['schema' => 5, 'entry' => array_key_first($steps), 'steps' => $steps]]
        );
        $id = (int) $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            (int) $this->seededOrder()->getId(),
            1
        )->getExecutionId();
        $this->om()->get(ExecuteConsumer::class)->process((string) $id);

        return $id;
    }

    /**
     * @param array<string, array{0: string, 1?: array<string, mixed>}> $actions one after the other
     * @return array<string, array<string, mixed>>
     */
    private function chain(array $actions): array
    {
        $keys = array_keys($actions);
        $steps = [];
        foreach ($keys as $position => $key) {
            $steps[$key] = [
                'type' => 'action',
                'action' => $actions[$key][0],
                'config' => $actions[$key][1] ?? [],
                'next' => $keys[$position + 1] ?? null,
            ];
        }
        return $steps;
    }
}
