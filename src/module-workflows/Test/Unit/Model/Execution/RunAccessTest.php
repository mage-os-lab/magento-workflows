<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Execution;

use Magento\Framework\DataObject;
use MageOS\Workflows\Api\RelationInterface;
use MageOS\Workflows\Api\ReturnsRecordsInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Execution\RunAccess;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\Workflows\Test\Unit\Stub\RecordingResourceConnection;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubRecordAccess;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

class RunAccessTest extends TestCase
{
    public function testTakesThePermissionForTheRecordOfTheRun(): void
    {
        $this->assertTrue($this->isAllowed('sales_order', 'add_comment', []));
        $this->assertTrue($this->isAllowed('sales_order', 'add_comment', ['customer']));
        $this->assertFalse($this->isAllowed('sales_order', 'add_comment', ['sales_order']));
    }

    public function testTakesThePermissionForWhatItsStepsLookedUp(): void
    {
        $this->assertFalse($this->isAllowed('sales_order', 'find_customers', ['customer']));
        $this->assertTrue($this->isAllowed('sales_order', 'find_customers', ['catalog_product']));
        $this->assertTrue($this->isAllowed('sales_order', 'gone', ['customer']));
        // Figures aren't records, but they take a permission, too
        $this->assertFalse($this->isAllowed('none', 'data.sales_figures', ['sales']));
        $this->assertTrue($this->isAllowed('none', 'add_comment', ['authoring']));
    }

    public function testTakesThePermissionForRelatedRecordsConditionsLookedAt(): void
    {
        $conditions = (string) json_encode(['conditions' => [['relation' => 'order.customer', 'conditions' => []]]]);
        $steps = ['steps' => ['a' => ['type' => 'branch', 'conditions_serialized' => $conditions]]];
        $checks = [['label' => 'Email', 'actual' => 'anna@example.com', 'record' => 'customer']];
        foreach ([[$steps, []], [['steps' => []], $checks]] as [$definition, $found]) {
            $run = [
                'execution_id' => '1',
                'entity_type' => 'sales_order',
                'definition_snapshot' => (string) json_encode($definition),
                'condition_checks' => (string) json_encode($found),
            ];
            $this->assertSame([1], $this->access(['customer'], [$run])->findHidden([1]));
            $this->assertSame([], $this->access(['catalog_product'], [$run])->findHidden([1]));

            $execution = new class () extends WorkflowExecution {
                public function __construct()
                {
                }
            };
            $execution->setData($run + [
                'context' => (string) json_encode(['workflow' => ['entity_type' => 'sales_order']]),
            ]);
            $this->assertFalse($this->access(['customer'])->isAllowed($execution));
            $this->assertTrue($this->access(['catalog_product'])->isAllowed($execution));
        }
    }

    public function testAListKnowsTheSame(): void
    {
        $definition = (string) json_encode(['steps' => ['a' => ['type' => 'action', 'action' => 'find_customers']]]);
        $runs = [
            ['execution_id' => '1', 'entity_type' => 'none', 'definition_snapshot' => $definition,
                'condition_checks' => null],
            ['execution_id' => '2', 'entity_type' => 'none', 'definition_snapshot' => '{}',
                'condition_checks' => null],
            ['execution_id' => '3', 'entity_type' => 'customer', 'definition_snapshot' => '{}',
                'condition_checks' => null],
        ];

        $this->assertSame([1, 3], $this->access(['customer'], $runs)->findHidden([1, 2, 3]));
        $this->assertSame([], $this->access([], $runs)->findHidden([1, 2, 3]));

        $runs[1]['definition_snapshot'] = str_replace('find_customers', 'data.sales_figures', $definition);
        $this->assertSame([2], $this->access(['sales'], $runs)->findHidden([1, 2, 3]));
    }

    /**
     * @param string[] $denied
     */
    private function isAllowed(string $entityType, string $action, array $denied): bool
    {
        $execution = new WorkflowExecutionStub();
        $execution->setContext((string) json_encode(['workflow' => ['entity_type' => $entityType]]));
        $execution->setDefinitionSnapshot((string) json_encode([
            'steps' => ['a' => ['type' => 'action', 'action' => $action], 'b' => ['type' => 'stop']],
        ]));

        return $this->access($denied)->isAllowed($execution);
    }

    /**
     * @param string[] $denied
     * @param array<int, array<string, string>> $runs what the table holds
     */
    private function access(array $denied, array $runs = []): RunAccess
    {
        $findCustomers = new class ('find_customers', '', 'customer') extends StubAction implements ReturnsRecordsInterface {
            public function getRecordType(): string
            {
                return 'customer';
            }

            public function getRecordFields(): array
            {
                return [];
            }

            public function getOutputFields(): array
            {
                return [];
            }
        };
        $resourceConnection = new RecordingResourceConnection();
        $resourceConnection->answers = [$runs];

        return new RunAccess(
            new StubRecordAccess(true, $denied),
            new ActionPool([
                'add_comment' => new StubAction('add_comment', '', 'authoring'),
                'find_customers' => $findCustomers,
                'data.sales_figures' => new StubAction('data.sales_figures', '', 'sales'),
            ]),
            $resourceConnection,
            new RelationPool(['order.customer' => new class implements RelationInterface {
                public function getCode(): string
                {
                    return 'order.customer';
                }

                public function getLabel(): string
                {
                    return 'The customer';
                }

                public function getSourceEntityType(): string
                {
                    return 'sales_order';
                }

                public function getTargetEntityType(): string
                {
                    return 'customer';
                }

                public function getCardinality(): string
                {
                    return self::CARDINALITY_ONE;
                }

                public function resolveIds(DataObject $source, ?int $websiteId): array
                {
                    return [];
                }
            }])
        );
    }
}
