<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Unit\Ui\Component\Listing\Column;

use Magento\Framework\Escaper;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\WorkflowsAdminExtension\Test\Unit\Stub\RecordingUrlBuilder;
use MageOS\Workflows\Model\Execution\RunDefinitions;
use MageOS\WorkflowsApprovals\Model\Decider;
use MageOS\WorkflowsApprovals\Model\DecisionEffects;
use MageOS\WorkflowsApprovals\Model\NoteFields;
use MageOS\WorkflowsApprovals\Model\NoteReaders;
use MageOS\WorkflowsApprovals\Ui\Component\Listing\Column\ApprovalActions;
use PHPUnit\Framework\TestCase;

class ApprovalActionsTest extends TestCase
{
    public function testDecidesRightInTheList(): void
    {
        $actions = $this->actions();

        $this->assertSame(['view', 'approve', 'reject'], array_keys($actions));
        $this->assertSame('Decide', (string) $actions['view']['label']);
        $this->assertSame('If you approve: on_approved.', (string) $actions['approve']['confirm']['message']);
    }

    /**
     * The question comes from the workflow and has values of the record in it
     */
    public function testTheQuestionIsShownAsText(): void
    {
        $confirm = $this->actions(['title' => '<img src=x onerror=alert(1)> ${ 1 }'])['approve']['confirm'];

        $this->assertSame('&lt;img src=x onerror=alert(1)&gt; ${ 1 }', (string) $confirm['title']);
        $this->assertTrue($confirm['__disableTmpl']);
    }

    public function testValuesThatAreNeededTakeTheForm(): void
    {
        $fields = [['key' => 'amount', 'label' => 'Amount', 'type' => 'number', 'required' => true]];

        $this->assertSame(['view', 'reject'], array_keys($this->actions([], ['payload_fields' => $fields])));
    }

    public function testARejectionAsksForTheNoteThatItNeeds(): void
    {
        $actions = $this->actions([], ['reject_needs_note' => true]);

        $this->assertSame(['internal_note', ''], $this->getField($actions['approve']));
        $this->assertSame(['internal_note', 'Say why you reject this.'], $this->getField($actions['reject']));
    }

    /**
     * @param array<string, mixed> $action
     * @return string[] name of the only field and what it says when it is empty
     */
    private function getField(array $action): array
    {
        $this->assertCount(1, $action['confirm']['fields']);

        return [$action['confirm']['fields'][0]['name'], (string) $action['confirm']['fields'][0]['required']];
    }

    public function testNothingToDecideWhenItIsOverOrForSomebodyElse(): void
    {
        foreach ([['status' => 'approved'], ['required_role' => 'Finance']] as $row) {
            $actions = $this->actions($row);

            $this->assertSame(['view'], array_keys($actions));
            $this->assertSame('View', (string) $actions['view']['label']);
        }
    }

    /**
     * @param array<string, string> $row
     * @param array<string, mixed> $config
     * @return array<string, array<string, mixed>>
     */
    private function actions(array $row = [], array $config = []): array
    {
        $definition = Definition::fromJson((string) json_encode(['schema' => 5, 'entry' => 'ask', 'steps' => [
            'ask' => [
                'type' => 'approval', 'config' => $config + ['title' => 'Cancel?', 'timeout' => 'P1D'],
                'on_approved' => 'end', 'on_rejected' => 'end', 'on_timeout' => 'end',
            ],
            'end' => ['type' => 'stop'],
        ]]));
        $services = [
            'urlBuilder' => new RecordingUrlBuilder(),
            'escaper' => new Escaper(),
            'decider' => new class extends Decider {
                public function __construct()
                {
                }

                public function mayDecide(?string $role, ?string $username, ?int $userId): bool
                {
                    return (string) $role === '';
                }
            },
            'noteFields' => new NoteFields(new NoteReaders(new StepNames(new ActionPool(), new StubTriggerRegistry()))),
            'effects' => new class extends DecisionEffects {
                public function __construct()
                {
                }

                public function get(Definition $definition, string $stepKey, string $decision): string
                {
                    return $decision;
                }
            },
            'runDefinitions' => new class ($definition) extends RunDefinitions {
                public function __construct(private readonly Definition $definition)
                {
                }

                public function get(array $executionIds): array
                {
                    return array_fill_keys($executionIds, $this->definition);
                }
            },
        ];
        $column = (new \ReflectionClass(ApprovalActions::class))->newInstanceWithoutConstructor();
        foreach ($services as $name => $service) {
            (new \ReflectionProperty(ApprovalActions::class, $name))->setValue($column, $service);
        }
        $column->setData('name', 'actions');
        $row += [
            'uuid' => 'u1', 'execution_id' => '7', 'step_key' => 'ask', 'status' => 'open', 'title' => 'Cancel?',
            'required_role' => null, 'assignee_user' => null, 'assignee_user_id' => null, 'entity_type' => 'sales_order',
        ];
        return $column->prepareDataSource(['data' => ['items' => [$row]]])['data']['items'][0]['actions'];
    }
}
