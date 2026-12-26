<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Ui\Component\Listing\Column;

use Magento\Framework\Escaper;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\WorkflowsAdminExtension\Test\Unit\Stub\FakeAuthorization;
use MageOS\WorkflowsAdminExtension\Test\Unit\Stub\RecordingUrlBuilder;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;
use MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column\StatusSwitch;
use MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column\WorkflowActions;
use PHPUnit\Framework\TestCase;

/**
 * What a row of the workflow list offers, and what its switch says
 */
class WorkflowActionsTest extends TestCase
{
    private const MAY_ALL = ['MageOS_Workflows::manage', 'MageOS_Workflows::enable'];

    public function testTheDeleteQuestionShowsTheNameAsText(): void
    {
        $actions = $this->actions('<img src=x onerror=alert(1)>', WorkflowInterface::STATUS_ENABLED, self::MAY_ALL);

        $this->assertSame(
            'Delete "&lt;img src=x onerror=alert(1)&gt;"?',
            (string) $actions['delete']['confirm']['title']
        );
        $this->assertTrue($actions['delete']['confirm']['__disableTmpl']);
    }

    /**
     * It changes nothing, so its switch is off, and turning it on makes it live.
     * Without an own action, nobody could end it.
     */
    public function testATrialRunCanBeStopped(): void
    {
        $status = WorkflowInterface::STATUS_SHADOW;
        $switch = $this->statusSwitch($status);

        $this->assertFalse($switch['is_on']);
        $this->assertSame('Trial run, changes nothing', $switch['status_note']);
        $this->assertTrue(isset($this->actions('My workflow', $status, self::MAY_ALL)['stop_trial']));
        $this->assertFalse(isset($this->actions('My workflow', $status, ['MageOS_Workflows::manage'])['stop_trial']));
        foreach ([WorkflowInterface::STATUS_ENABLED, WorkflowInterface::STATUS_DISABLED] as $other) {
            $this->assertFalse(isset($this->actions('My workflow', $other, self::MAY_ALL)['stop_trial']));
        }
        $this->assertTrue($this->statusSwitch(WorkflowInterface::STATUS_ENABLED)['is_on']);
    }

    public function testChangesOfALiveWorkflowCanBeAppliedFromTheList(): void
    {
        $changed = ['has_draft' => '1', 'version' => '3'];
        $on = $this->actions('A', WorkflowInterface::STATUS_ENABLED, self::MAY_ALL, $changed);
        $off = $this->actions('A', WorkflowInterface::STATUS_DISABLED, self::MAY_ALL, $changed);

        $this->assertStringContainsString('From now on', (string) $on['apply']['confirm']['message']);
        $this->assertStringContainsString('stays off', (string) $off['apply']['confirm']['message']);
        $this->assertFalse(isset($this->actions('A', 1, ['MageOS_Workflows::enable'], $changed)['apply']));
        $this->assertFalse(isset($this->actions('A', 1, self::MAY_ALL, ['has_draft' => '0', 'version' => '3'])['apply']));
        $this->assertFalse(isset($this->actions('A', 0, self::MAY_ALL, ['has_draft' => '1', 'version' => '0'])['apply']));
    }

    public function testFailedRunsCanBeTriedAgainTogether(): void
    {
        $status = WorkflowInterface::STATUS_ENABLED;
        $may = ['MageOS_Workflows::manual_run'];

        $this->assertFalse(isset($this->actions('A', $status, $may)['retry']));
        $this->assertFalse(isset($this->actions('A', $status, self::MAY_ALL, ['errors' => 2])['retry']));
        $this->assertSame(
            'Try 3 failed runs again?',
            (string) $this->actions('A', $status, $may, ['errors' => '2', 'retrying' => '1'])['retry']['confirm']['title']
        );
    }

    /**
     * @param string[] $permissions
     * @param array<string, mixed> $numbers
     * @return array<string, array<string, mixed>>
     */
    private function actions(string $name, int $status, array $permissions, array $numbers = []): array
    {
        $column = (new \ReflectionClass(WorkflowActions::class))->newInstanceWithoutConstructor();
        $properties = [
            'urlBuilder' => new RecordingUrlBuilder(),
            'authorization' => new FakeAuthorization(array_fill_keys($permissions, true)),
            'escaper' => new Escaper(),
            'editorUrl' => new class extends EditorUrl {
                public function __construct()
                {
                }

                public function get(?int $workflowId = null, string $entityType = ''): string
                {
                    return 'edit/' . $workflowId;
                }

                public function hasVisualEditor(): bool
                {
                    return true;
                }
            },
        ];
        foreach ($properties as $property => $value) {
            if (property_exists($column, $property)) {
                (new \ReflectionProperty(WorkflowActions::class, $property))->setValue($column, $value);
            }
        }
        $column->setData('name', 'actions');
        $row = ['workflow_id' => '7', 'name' => $name, 'status' => (string) $status] + $numbers;

        return $column->prepareDataSource(['data' => ['items' => [$row]]])['data']['items'][0]['actions'];
    }

    /**
     * @return array<string, mixed>
     */
    private function statusSwitch(int $status): array
    {
        $column = (new \ReflectionClass(StatusSwitch::class))->newInstanceWithoutConstructor();

        return $column->prepareDataSource(['data' => ['items' => [['status' => (string) $status]]]])['data']['items'][0];
    }
}
