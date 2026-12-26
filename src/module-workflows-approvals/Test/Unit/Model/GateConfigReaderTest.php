<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Unit\Model;

use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsApprovals\Model\GateConfigReader;
use MageOS\WorkflowsApprovals\Test\Unit\Stub\FakeWorkflowExecutionRepository;
use PHPUnit\Framework\TestCase;

/**
 * The single reader behind bulk-decide, the decision panel's payload form, the
 * park notification's notify_emails, and the execution-view panel's gate check.
 */
class GateConfigReaderTest extends TestCase
{
    private const EXEC_ID = 55;

    private function reader(array $config, string $stepKey = 'gate', string $type = 'approval'): GateConfigReader
    {
        $repo = new FakeWorkflowExecutionRepository();
        $definition = (string) json_encode([
            'schema' => 4,
            'entry' => $stepKey,
            'steps' => [
                $stepKey => array_merge(['type' => $type, 'config' => $config], $type === 'approval' ? [
                    'on_approved' => 'done',
                    'on_rejected' => 'done',
                    'on_timeout' => 'done',
                ] : ['next' => 'done']),
                'done' => ['type' => 'stop'],
            ],
        ]);
        $execution = (new WorkflowExecutionStub())->setExecutionId(self::EXEC_ID)->setDefinitionSnapshot($definition);
        $repo->seed($execution);
        return new GateConfigReader($repo);
    }

    public function testGetConfigReturnsStepConfig(): void
    {
        $reader = $this->reader(['title' => 'Approve me', 'timeout' => 'P1D']);
        $this->assertSame('Approve me', $reader->getConfig(self::EXEC_ID, 'gate')['title']);
    }

    public function testGetConfigReturnsEmptyForUnknownExecution(): void
    {
        $reader = new GateConfigReader(new FakeWorkflowExecutionRepository());
        $this->assertSame([], $reader->getConfig(999, 'gate'));
    }

    public function testGetConfigReturnsEmptyForUnknownStep(): void
    {
        $reader = $this->reader(['title' => 'x', 'timeout' => 'P1D']);
        $this->assertSame([], $reader->getConfig(self::EXEC_ID, 'nope'));
    }

    public function testCanBeDecidedTogetherUnlessTheStepSaysNo(): void
    {
        $base = ['title' => 'x', 'timeout' => 'P1D'];
        $this->assertTrue($this->reader($base)->isBulkAllowed(self::EXEC_ID, 'gate', true));
        $this->assertFalse($this->reader($base + ['allow_bulk' => false])->isBulkAllowed(self::EXEC_ID, 'gate', true));
    }

    public function testAYesThatNeedsDetailsHasNoPlaceForThemInTheList(): void
    {
        $fields = [['key' => 'amount', 'label' => 'Amount', 'type' => 'number', 'required' => true]];
        $reader = $this->reader(['title' => 'x', 'timeout' => 'P1D', 'payload_fields' => $fields]);

        $this->assertFalse($reader->isBulkAllowed(self::EXEC_ID, 'gate', true));
        $this->assertTrue($reader->isBulkAllowed(self::EXEC_ID, 'gate', false));
    }

    public function testGetPayloadFieldsNullWhenNoneDeclared(): void
    {
        $reader = $this->reader(['title' => 'x', 'timeout' => 'P1D']);
        $this->assertNull($reader->getPayloadFields(self::EXEC_ID, 'gate'));
    }

    public function testGetPayloadFieldsReturnsDeclaredList(): void
    {
        $fields = [['key' => 'amount', 'label' => 'Amount', 'type' => 'number', 'required' => true]];
        $reader = $this->reader(['title' => 'x', 'timeout' => 'P1D', 'payload_fields' => $fields]);
        $this->assertSame($fields, $reader->getPayloadFields(self::EXEC_ID, 'gate'));
    }
}
