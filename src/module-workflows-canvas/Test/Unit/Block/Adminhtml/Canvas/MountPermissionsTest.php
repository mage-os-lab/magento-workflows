<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Test\Unit\Block\Adminhtml\Canvas;

use MageOS\Workflows\Test\Unit\Stub\StubAction;
use PHPUnit\Framework\TestCase;

/**
 * What the editor learns depends on what the person may do
 */
class MountPermissionsTest extends TestCase
{
    public function testNamesEveryActionButOffersOnlyThoseThePersonMayUse(): void
    {
        $config = $this->getConfig(['MageOS_Workflows::view' => true]);

        $this->assertSame(
            [
                'order.hold' => ['label' => 'Hold Order', 'group' => 'Flow'],
                'flow.log' => ['label' => 'Write to Log', 'group' => 'Flow'],
            ],
            $config['actions']
        );
        $this->assertSame(['flow.log'], array_column($config['actionsMeta'], 'code'));
    }

    public function testStepsNobodyMayAddCanStillBeRead(): void
    {
        $form = [['name' => 'reason', 'label' => 'Reason', 'type' => 'text', 'help' => 'Write why.']];
        $json = MountBuilder::create()
            ->withGrants(['MageOS_Workflows::view' => true])
            ->withActions([
                new StubAction('order.hold', 'Hold Order', 'MageOS_Workflows::action_sales', ['sales_order'], $form),
                new StubAction('flow.log', 'Write to Log'),
            ])
            ->build()
            ->getConfigJson();
        [$action] = $actions = json_decode($json, true)['actionsToRead'];

        $this->assertCount(1, $actions);
        $this->assertSame('order.hold', $action['code']);
        $this->assertSame([['name' => 'reason', 'label' => 'Reason', 'type' => 'text']], $action['configForm']);
    }

    public function testStoredKeysNeedTheirOwnPermission(): void
    {
        $without = $this->getConfig(['MageOS_Workflows::manage' => true]);
        $this->assertFalse($without['grants']['secrets']);
        $this->assertSame('', $without['endpoints']['secretSave']);

        $with = $this->getConfig(['MageOS_Workflows::manage' => true, 'MageOS_Workflows::secrets' => true]);
        $this->assertTrue($with['grants']['secrets']);
        $this->assertStringContainsString('mageos_workflows/secret/save', $with['endpoints']['secretSave']);
    }

    /**
     * The shop compares a test with what is stored
     */
    public function testATestSaysWhichWorkflowItIsAbout(): void
    {
        foreach (['7' => '/mageos_workflows/data/test/workflow_id/7', '' => '/mageos_workflows/data/test'] as $id => $url) {
            $json = MountBuilder::create()->withParams(['workflow_id' => (string) $id])->build()->getConfigJson();
            $this->assertSame($url, json_decode($json, true)['endpoints']['test']);
        }
    }

    public function testNoActionsAreStillAMap(): void
    {
        $this->assertStringContainsString('"actions":{}', MountBuilder::create()->build()->getConfigJson());
    }

    /**
     * @param array<string, bool> $grants
     * @return array<string, mixed>
     */
    private function getConfig(array $grants): array
    {
        $json = MountBuilder::create()
            ->withGrants($grants)
            ->withActions([
                new StubAction('order.hold', 'Hold Order', 'MageOS_Workflows::action_sales'),
                new StubAction('flow.log', 'Write to Log'),
            ])
            ->build()
            ->getConfigJson();

        return json_decode($json, true);
    }
}
