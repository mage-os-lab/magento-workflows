<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Test\Integration\Model;

use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Model\Execution\RunAccess;
use MageOS\Workflows\Model\Execution\RunHistory;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsCanvas\Model\RunPath;
use MageOS\WorkflowsSales\Model\Rule\Condition\Order\Attribute as OrderAttribute;
use MageOS\WorkflowsSales\Model\Rule\Condition\Order\Combine as OrderCombine;
use PHPUnit\Framework\TestCase;

/**
 * The picture of a run says why it stopped, like the test in the editor.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class RunPathTest extends TestCase
{
    use WorkflowEngineTestTrait;

    protected function setUp(): void
    {
        $access = $this->createStub(RunAccess::class);
        $access->method('isAllowed')->willReturn(true);
        $this->om()->addSharedInstance($access, RunAccess::class);
    }

    protected function tearDown(): void
    {
        $this->om()->removeSharedInstance(RunAccess::class);
    }

    public function testASkippedRunHasAllConditionsWithWhatWasFoundOrNotChecked(): void
    {
        $executionId = $this->startRun(['grand_total' => '1000', 'customer_email' => 'nobody@example.com'], []);

        $path = $this->path()->get($executionId);
        self::assertSame(['skipped', null, []], [$path['status'], $path['waiting_for'], $path['steps']]);
        self::assertSame([false, true], array_reverse(array_column($path['conditions'], 'checked')));
        self::assertSame('$100.00', $path['conditions'][0]['actual']);
        self::assertNull($path['conditions'][1]['actual']);
    }

    public function testStepsHaveIsoTimesConditionsAndFailedAttempts(): void
    {
        $executionId = $this->startRun([], [
            's1' => [
                'type' => 'branch',
                'conditions_serialized' => $this->conditions(['grand_total' => '1000']),
                'on_true' => null,
                'on_false' => 's2',
            ],
            's2' => ['type' => 'delay', 'config' => ['duration' => 'PT1H'], 'next' => null],
        ]);
        $history = $this->om()->get(RunHistory::class);
        $history->add([$executionId], RunHistory::FAILED, null, 's1', 'The server is down.');
        $history->add([$executionId], RunHistory::CONTINUED, 'anna', 's1');

        $path = $this->path()->get($executionId);
        self::assertSame(['waiting', 'time'], [$path['status'], $path['waiting_for']]);
        [$branch, $delay] = $path['steps'];
        self::assertSame('on_false', $branch['edge_taken']);
        self::assertSame('$100.00', $branch['checks'][0]['checks'][0]['actual']);
        self::assertSame(['The server is down.', 'anna'], [
            $branch['attempts'][0]['error'], $branch['attempts'][0]['continued_by'],
        ]);
        foreach ([$branch['started_at'], $branch['attempts'][0]['at'], $delay['resume_at']] as $time) {
            self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $time);
        }
        self::assertNull($delay['finished_at']);
    }

    public function testAPathWithoutStepsIsPartOfIt(): void
    {
        $path = $this->path()->get($this->startRun([], [
            's1' => [
                'type' => 'branch',
                'conditions_serialized' => $this->conditions(['grand_total' => '1000']),
                'on_true' => 's2',
                'on_false' => null,
            ],
            's2' => ['type' => 'delay', 'config' => ['duration' => 'PT1H'], 'next' => null],
        ]));

        self::assertSame(['s1' => 'on_false'], array_column($path['steps'], 'edge_taken', 'step_key'));
        self::assertSame('nothing', $path['result']['level']);
        self::assertStringEndsWith('(it was $100.00)', $path['result']['text']);
    }

    public function testAnUnknownRunIsAnError(): void
    {
        $this->expectException(NoSuchEntityException::class);
        $this->path()->get(999999);
    }

    private function path(): RunPath
    {
        return $this->om()->create(RunPath::class);
    }

    /**
     * @param array<string, string> $conditions order attribute => lowest value
     * @param array<string, mixed> $steps
     */
    private function startRun(array $conditions, array $steps): int
    {
        $workflow = $this->createWorkflow([
            'conditions' => $conditions === [] ? null : $this->conditions($conditions),
            'definition' => ['schema' => 2, 'entry' => array_key_first($steps) ?? 'end', 'steps' => $steps ?: [
                'end' => ['type' => 'stop'],
            ]],
        ]);
        $executionId = (int) $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            (int) $this->seededOrder()->getId(),
            1
        )->getExecutionId();
        $this->om()->get(ExecuteConsumer::class)->process((string) $executionId);

        return $executionId;
    }

    /**
     * @param array<string, string> $conditions
     */
    private function conditions(array $conditions): string
    {
        return (string) json_encode([
            'type' => OrderCombine::class,
            'aggregator' => 'all',
            'value' => '1',
            'conditions' => array_map(static fn (string $attribute, string $value): array => [
                'type' => OrderAttribute::class,
                'attribute' => $attribute,
                'operator' => $attribute === 'grand_total' ? '>=' : '==',
                'value' => $value,
            ], array_keys($conditions), $conditions),
        ]);
    }
}
