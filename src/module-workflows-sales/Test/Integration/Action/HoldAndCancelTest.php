<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Action;

use Magento\TestFramework\Mail\Template\TransportBuilderMock;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\DryRun\DryRunRequest;
use MageOS\Workflows\Model\DryRun\DryRunService;
use MageOS\Workflows\Model\DryRun\TraceStep;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Nobody hears that an order was canceled or shipped when it wasn't
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 * @magentoAppIsolation enabled
 */
class HoldAndCancelTest extends TestCase
{
    use WorkflowEngineTestTrait;

    public function testCancelsAnOrderThatIsOnHold(): void
    {
        $id = $this->execute(['hold' => 'order.hold', 'cancel' => 'order.cancel', 'mail' => 'notify.email']);

        $this->assertSame(WorkflowExecutionInterface::STATUS_COMPLETE, $this->reloadExecution($id)->getStatus());
        $this->assertSame('canceled', $this->seededOrder()->getState());
        $this->assertNotNull($this->om()->get(TransportBuilderMock::class)->getSentMessage());
    }

    public function testStepsBehindOneThatFailedDontRun(): void
    {
        $steps = ['hold' => 'order.hold', 'ship' => 'order.create_shipment', 'mail' => 'notify.email'];
        $test = $this->test($steps);
        $id = $this->execute($steps);

        $this->assertSame(WorkflowExecutionInterface::STATUS_FAILED, $this->reloadExecution($id)->getStatus());
        $rows = array_column($this->stepRows($id), 'error', 'step_key');
        $this->assertSame(['hold', 'ship'], array_keys($rows));
        $this->assertStringContainsString('is on hold', $rows['ship']);
        $this->assertNull($this->om()->get(TransportBuilderMock::class)->getSentMessage());

        $this->assertSame('would_fail', $test['ship']->getStatus()->value, 'The test said so before');
        $this->assertStringContainsString($rows['ship'], (string) $test['ship']->getWould());
        $this->assertSame('production_stops_here', $test['mail']->getStatus()->value);
    }

    public function testAConditionInATestSeesWhatTheStepBeforeWouldHaveChanged(): void
    {
        $check = [
            'type' => 'branch',
            'conditions_serialized' => $this->orderCondition('status', '==', 'holded'),
            'on_true' => null,
            'on_false' => null,
        ];
        $test = $this->test(['hold' => 'order.hold'], ['check' => $check]);
        $this->assertSame('on_true', $test['check']->getEdgeTaken());
        $this->assertFalse($test['check']->isStale(), 'What this step changes is known');

        $check['conditions_serialized'] = $this->orderCondition('base_total_paid', '>', '0');
        $test = $this->test(['invoice' => 'order.create_invoice'], ['check' => $check]);
        $this->assertSame('on_false', $test['check']->getEdgeTaken());
        $this->assertTrue($test['check']->isStale(), 'A test can\'t know the totals after an invoice');
        $this->assertSame('processing', $this->seededOrder()->getState());
    }

    public function testStepsUseTheValuesOfATestInsteadOfTheStoredOnes(): void
    {
        $check = ['check' => [
            'type' => 'branch',
            'conditions_serialized' => $this->orderCondition('grand_total', '>', '300'),
            'on_true' => null,
            'on_false' => null,
        ]];
        $order = ['entity_id' => (int) $this->seededOrder()->getId(), 'grand_total' => 500, 'state' => 'canceled'];

        $this->assertSame('on_false', $this->test(['hold' => 'order.hold'], $check)['check']->getEdgeTaken());
        $test = $this->test(['hold' => 'order.hold'], $check, $order);
        $this->assertSame('on_true', $test['check']->getEdgeTaken());
        $this->assertSame('would_fail', $test['hold']->getStatus()->value, 'A canceled order can\'t go on hold');
    }

    public function testATestKnowsTheShipmentOfTheStepBefore(): void
    {
        $test = $this->test(['ship' => 'order.create_shipment', 'track' => 'order.add_tracking']);

        $this->assertSame('would_run', $test['track']->getStatus()->value, (string) $test['track']->getWould());
        $this->assertStringContainsString('T1', (string) $test['track']->getWould());
        $this->assertCount(0, $this->seededOrder()->getShipmentsCollection(), 'Nothing really happened');
    }

    /**
     * @param array<string, string> $actions
     */
    private function execute(array $actions): int
    {
        $workflow = $this->createWorkflow(['definition' => $this->definition($actions)]);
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
     * @param array<string, string> $actions
     * @param array<string, array<string, mixed>> $last a step after them
     * @param array<string, mixed>|null $payload values to test with
     * @return array<string, TraceStep>
     */
    private function test(array $actions, array $last = [], ?array $payload = null): array
    {
        $definition = $this->definition($actions);
        $definition['steps'][array_key_last($actions)]['next'] = array_key_first($last);
        $definition['steps'] += $last;
        $trace = $this->om()->get(DryRunService::class)->run(new DryRunRequest(
            (string) json_encode($definition),
            null,
            'sales_order',
            entityId: (int) $this->seededOrder()->getId(),
            triggerPayload: $payload
        ));
        $steps = [];
        foreach ($trace->getSteps() as $step) {
            $steps[$step->getStepKey()] = $step;
        }
        return $steps;
    }

    /**
     * @param array<string, string> $actions one after the other
     * @return array<string, mixed>
     */
    private function definition(array $actions): array
    {
        $config = [
            'notify.email' => ['to' => 'jane@example.com', 'subject' => 'Done', 'body' => 'Your order was canceled'],
            'order.add_tracking' => ['carrier_code' => 'custom', 'track_number' => 'T1'],
        ];
        $keys = array_keys($actions);
        $steps = [];
        foreach ($keys as $position => $key) {
            $steps[$key] = [
                'type' => 'action',
                'action' => $actions[$key],
                'config' => $config[$actions[$key]] ?? [],
                'next' => $keys[$position + 1] ?? null,
            ];
        }
        return ['schema' => 5, 'entry' => $keys[0], 'steps' => $steps];
    }
}
