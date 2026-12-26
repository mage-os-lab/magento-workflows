<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Ui\Component\Listing\Column;

use MageOS\WorkflowsAdminExtension\Test\Unit\Stub\FakeAuthorization;
use MageOS\WorkflowsAdminExtension\Test\Unit\Stub\RecordingUrlBuilder;
use MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column\ExecutionActions;
use PHPUnit\Framework\TestCase;

class ExecutionActionsTest extends TestCase
{
    public function testOffersWhatWorksForTheRun(): void
    {
        foreach ([
            'failed' => ['failed', null, true, ['view', 'resume', 'retry']],
            'canceled' => ['cancelled', null, true, ['view', 'resume', 'retry']],
            'waits for the next attempt' => ['waiting', 'retry', true, ['view', 'resume', 'cancel']],
            'waits for time' => ['waiting', 'time', true, ['view', 'cancel']],
            'waits for a decision' => ['waiting', 'approval', true, ['view', 'cancel']],
            'done' => ['complete', null, true, ['view']],
            'skipped' => ['skipped', null, true, ['view']],
            'only looking' => ['failed', null, false, ['view']],
        ] as $case => [$status, $waitingFor, $canRun, $expected]) {
            $actions = $this->actions($status, $waitingFor, $canRun);

            $this->assertSame($expected, array_keys($actions), $case);
            foreach (array_diff_key($actions, ['view' => 1]) as $action) {
                $this->assertTrue($action['post']);
                $this->assertTrue((string) $action['confirm']['yes'] !== '');
            }
        }
    }

    public function testSaysWhenTheUserHasToDecide(): void
    {
        $this->assertSame('Decide', (string) $this->actions('waiting', 'approval', false)['view']['label']);
        $this->assertSame('View', (string) $this->actions('waiting', 'approval', false, false)['view']['label']);
        $this->assertSame('View', (string) $this->actions('waiting', 'time', false)['view']['label']);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function actions(string $status, ?string $waitingFor, bool $canRun, bool $canDecide = true): array
    {
        $column = (new \ReflectionClass(ExecutionActions::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ExecutionActions::class, 'urlBuilder'))->setValue($column, new RecordingUrlBuilder());
        (new \ReflectionProperty(ExecutionActions::class, 'authorization'))->setValue(
            $column,
            new FakeAuthorization([
                'MageOS_Workflows::manual_run' => $canRun,
                'MageOS_WorkflowsApprovals::approvals_decide' => $canDecide,
            ])
        );
        $column->setData('name', 'actions');
        $run = ['execution_id' => '7', 'status' => $status, 'waiting_for' => $waitingFor, 'current_step' => 'hold'];

        return $column->prepareDataSource(['data' => ['items' => [$run]]])['data']['items'][0]['actions'];
    }
}
