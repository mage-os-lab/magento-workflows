<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCode\Test\Integration;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Validation\Check\ResultFieldsCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsCode\Model\Worker;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class TransformationTest extends TestCase
{
    use WorkflowEngineTestTrait;

    public function testThePickerCanDescribeResultsAndRowFieldsWithoutAnOrder(): void
    {
        $definition = Definition::fromArray($this->graph());
        $catalog = $this->om()->get(VariableCatalog::class);
        $lists = array_column($catalog->getStepVariables($definition, 'each', [], []), null, 'path');
        self::assertSame('list', $lists['steps.quote.parcels']['type']);
        self::assertSame(['label', 'qty'], $lists['steps.quote.parcels']['columns']);
        self::assertSame([], $lists['steps.quote.parcels']['record_types']);
        $body = array_column($catalog->getStepVariables($definition, 'label', [], []), null, 'path');
        self::assertArrayHasKey('item.label', $body);
        self::assertArrayHasKey('item.qty', $body);
        self::assertArrayHasKey('steps.quote.eligible', $body);
    }

    public function testEditingTheDeclarationNamesTheStepsUsingOldScalarsAndColumns(): void
    {
        $graph = $this->graph();
        $graph['steps']['quote']['config']['outputs'] = '{"eligible":"boolean","parcels":[{"label":"string"}]}';
        $problems = $this->om()->get(ResultFieldsCheck::class)->check(
            new ValidationSubject(json_encode($graph, JSON_THROW_ON_ERROR), enabled: true),
            new ValidationContext()
        );
        self::assertCount(2, $problems);
        self::assertStringContainsString('qty', $problems[0]->getMessage());
        self::assertStringContainsString('amount', $problems[1]->getMessage());
    }

    public function testReplacingTheListWithANumberPointsToTheLoop(): void
    {
        $graph = $this->graph();
        $graph['steps']['quote']['config']['outputs'] = '{"amount":"number","parcels":"integer"}';
        $problems = $this->om()->get(ResultFieldsCheck::class)->check(
            new ValidationSubject(json_encode($graph, JSON_THROW_ON_ERROR), enabled: true),
            new ValidationContext()
        );
        self::assertCount(1, $problems);
        self::assertSame('each', $problems[0]->getStepKey());
        self::assertSame('list', $problems[0]->getField());
    }

    public function testTheQueueUsesNativeValuesAndRunsEachReturnedRowOnce(): void
    {
        $id = $this->runGraph($this->graph());
        $run = $this->reloadExecution($id);
        self::assertSame('complete', $run->getStatus());
        self::assertSame(['quote', 'each', 'label', 'label', 'done'], $this->stepKeys($id));
        $steps = $this->stepRows($id);
        $output = static fn (int $i): array => json_decode($steps[$i]['result'], true, 512, JSON_THROW_ON_ERROR)['output'];
        $details = $this->om()->get(\MageOS\WorkflowsAdminUi\Model\Execution\StepDescriber::class)
            ->describe($steps[0], $this->graph()['steps']['quote']);
        self::assertSame([], $details['input']);
        self::assertSame('Yes', $details['output']['eligible']);
        self::assertStringContainsString('Gift wrap', $details['output']['parcels']);
        self::assertSame('Order {{ trigger.increment_id }}', $details['output']['Console log']);
        self::assertTrue($output(0)['eligible']);
        self::assertSame(2, $output(1)['count']);
        self::assertSame('Packing slip × 1', $output(2)['message']);
        self::assertSame('Gift wrap × 2', $output(3)['message']);
        self::assertStringContainsString('Order value', $output(4)['message']);
        self::assertSame('Order {{ trigger.increment_id }}', $output(0)['console']);
    }

    public function testAnIncorrectReturnTypeStopsBeforeTheNextStepWithoutARecordInTheError(): void
    {
        $graph = $this->graph();
        $graph['steps']['quote']['config']['code'] = 'export default input => ({ eligible: input.number })';
        $id = $this->runGraph($graph);
        self::assertSame('failed', $this->reloadExecution($id)->getStatus());
        self::assertSame(['quote'], $this->stepKeys($id));
        self::assertStringContainsString('declared fields', $this->stepRows($id)[0]['error']);
        self::assertStringNotContainsString((string) $this->seededOrder()->getIncrementId(), $this->stepRows($id)[0]['error']);
    }

    private function runGraph(array $graph): int
    {
        if (!getenv('WORKFLOWS_TEST_NODE')) {
            self::markTestSkipped('Enable the optional JavaScript runner in this test shop.');
        }
        self::assertTrue($this->om()->get(Worker::class)->isAvailable());
        $workflow = $this->createWorkflow(['definition' => $graph]);
        $execution = $this->seedExecution(
            (int) $workflow->getWorkflowId(), $workflow->getDefinition(),
            (int) $this->seededOrder()->getId(), 1, [], $workflow->getVersion()
        );
        $id = (int) $execution->getExecutionId();
        $consumer = $this->om()->get(ExecuteConsumer::class);
        $consumer->process((string) $id);
        $consumer->process((string) $id);
        return $id;
    }

    private function graph(): array
    {
        $code = <<<'JS'
export default function main(input) {
    console.log("Order", "{{ trigger.increment_id }}");
    return {
        eligible: Number(input.total) > 0,
        amount: Number(input.total),
        parcels: [{ label: "Packing slip", qty: 1 }, { label: "Gift wrap", qty: 2 }]
    };
}
JS;
        return ['schema' => 5, 'entry' => 'quote', 'steps' => [
            'quote' => [
                'type' => 'action', 'action' => 'flow.run_code',
                'config' => [
                    'inputs' => '{"total":"trigger.grand_total","number":"trigger.increment_id"}',
                    'outputs' => '{"eligible":"boolean","amount":"number","parcels":[{"label":"string","qty":"integer"}]}',
                    'code' => $code,
                ],
                'next' => 'each',
            ],
            'each' => ['type' => 'foreach', 'list' => 'steps.quote.parcels', 'body' => 'label', 'next' => 'done'],
            'label' => [
                'type' => 'action', 'action' => 'flow.log',
                'config' => ['message' => '{{ item.label }} × {{ item.qty }}'], 'next' => null,
            ],
            'done' => [
                'type' => 'action', 'action' => 'flow.log',
                'config' => ['message' => 'Order value {{ steps.quote.amount }}'], 'next' => null,
            ],
        ]];
    }
}
