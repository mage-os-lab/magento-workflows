<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Test\Unit\Block\Adminhtml\Canvas;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Definition\Definition;
use PHPUnit\Framework\TestCase;

/**
 * Canvas-first authoring of a NEW workflow (work package P1).
 *
 * With no workflow_id the mount used to bootstrap `workflow: null`, which the
 * React app reads as "nothing to edit" and falls back to a read-only empty
 * viewer (its editable gate is `workflow.definition !== null`). A manager now
 * gets a blank workflow document instead, so the canvas can author one from
 * scratch and post it through the admin Save controller — which creates the
 * record. A ::view-only admin keeps the old null: there is nothing to view and
 * nothing they may author.
 *
 * The JSON *string* is asserted for the steps map, not just the decoded array:
 * an empty PHP array would encode as `[]` and change the document's type on the
 * wire, so the blank definition must carry a stdClass.
 */
class MountNewWorkflowBootstrapTest extends TestCase
{
    public function testManagerWithNoWorkflowIdGetsABlankWorkflowDocument(): void
    {
        $workflow = $this->config($this->manageJson())['workflow'];

        $this->assertTrue(is_array($workflow), 'A manager must get a blank workflow, not null');
        $this->assertSame(0, $workflow['id']);
        $this->assertSame('', $workflow['name']);
        $this->assertSame(WorkflowInterface::STATUS_DISABLED, $workflow['status']);
        $this->assertSame('', $workflow['entityType']);
        $this->assertSame(WorkflowInterface::TRIGGER_TYPE_EVENT, $workflow['triggerType']);
        $this->assertSame('', $workflow['triggerRef']);
        $this->assertNull($workflow['conditionsSerialized']);
        $this->assertSame(1, $workflow['loopGuardDepth']);
        $this->assertSame([], $workflow['websiteIds']);
        $this->assertSame('', $workflow['fanOutRelation']);
        $this->assertSame('', $workflow['fanOutCap']);
    }

    /**
     * Same keys as the loaded-workflow branch, so the client has one shape to
     * consume whether it opened an existing workflow or a blank one.
     */
    public function testBlankWorkflowCarriesTheSameKeysAsALoadedOne(): void
    {
        $this->assertSame(
            [
                'id',
                'name',
                'status',
                'entityType',
                'triggerType',
                'triggerRef',
                'conditionsSerialized',
                'loopGuardDepth',
                'websiteIds',
                'fanOutRelation',
                'fanOutCap',
                'definition',
            ],
            array_keys($this->config($this->manageJson())['workflow'])
        );
    }

    public function testBlankDefinitionDeclaresTheCurrentSchemaAndNoEntry(): void
    {
        $definition = $this->config($this->manageJson())['workflow']['definition'];

        $this->assertSame(Definition::SCHEMA_VERSION, $definition['schema']);
        $this->assertNull($definition['entry']);
        $this->assertSame([], $definition['steps']);
    }

    public function testBlankDefinitionEncodesStepsAsAnObjectNotAnArray(): void
    {
        $this->assertStringContainsString(
            '"definition":{"schema":' . Definition::SCHEMA_VERSION . ',"steps":{},"entry":null}',
            $this->manageJson(),
            'steps is a MAP: an empty PHP array would emit [] and change the document type'
        );
    }

    public function testReadyMadeWorkflowsAreOfferedWhereANewOneStarts(): void
    {
        $this->assertSame(['hold'], array_column($this->config($this->manageJson())['templates'], 'code'));

        $builder = MountBuilder::create()->withGrants(['MageOS_Workflows::manage' => true]);
        $this->assertSame(
            [],
            $this->config($builder->withParams(['template' => 'hold'])->build()->getConfigJson())['templates']
        );
        $this->assertFalse(isset($this->config(MountBuilder::create()->build()->getConfigJson())['templates']));
    }

    public function testViewOnlyAdminWithNoWorkflowIdStillGetsNull(): void
    {
        $config = $this->config(
            MountBuilder::create()
                ->withGrants(['MageOS_Workflows::view' => true])
                ->build()
                ->getConfigJson()
        );

        $this->assertNull($config['workflow']);
        $this->assertFalse($config['grants']['manage']);
    }

    public function testADeletedWorkflowIsNotOpenedAsANewOne(): void
    {
        $builder = MountBuilder::create()->withGrants(['MageOS_Workflows::manage' => true]);

        $this->assertNull(
            $this->config($builder->withParams(['workflow_id' => '9999'])->build()->getConfigJson())['workflow']
        );
    }

    public function testWorkflowIdStaysNullSoTheSavePostCreatesARecord(): void
    {
        // The client posts workflow_id from `workflowId`, and the Save
        // controller creates a record only when that param is empty.
        $this->assertNull($this->config($this->manageJson())['workflowId']);
    }

    public function testWorkflowOptionsAreEmittedForEveryFormSelect(): void
    {
        $json = MountBuilder::create()
            ->withGrants(['MageOS_Workflows::manage' => true])
            ->withOptionSource('entityTypeSource', [['value' => 'order', 'label' => 'Order']])
            ->withOptionSource('websiteSource', [['value' => 1, 'label' => 'Main Website']])
            ->build()
            ->getConfigJson();

        $options = $this->config($json)['workflowOptions'];

        $this->assertSame(['entityTypes', 'websites'], array_keys($options));
        $this->assertSame([['value' => 'order', 'label' => 'Order']], $options['entityTypes']);
        // A number reaches the client as a text
        $this->assertSame([['value' => '1', 'label' => 'Main Website']], $options['websites']);
    }

    /**
     * Editing a saved workflow needs the same lists, and so does a ::view-only
     * admin's read-only panel — the key is unconditional.
     */
    public function testWorkflowOptionsAreEmittedEvenWithoutManage(): void
    {
        $config = $this->config(MountBuilder::create()->build()->getConfigJson());

        $this->assertArrayHasKey('workflowOptions', $config);
        $this->assertSame(['entityTypes', 'websites'], array_keys($config['workflowOptions']));
    }

    /**
     * Nested optgroup rows have no scalar value; they are skipped rather than
     * cast to "Array".
     */
    public function testGroupedOptionRowsAreSkipped(): void
    {
        $json = MountBuilder::create()
            ->withOptionSource('websiteSource', [
                ['value' => 1, 'label' => 'Main Website'],
                ['label' => 'Group', 'value' => [['value' => 2, 'label' => 'Nested']]],
            ])
            ->build()
            ->getConfigJson();

        $this->assertSame(
            [['value' => '1', 'label' => 'Main Website']],
            $this->config($json)['workflowOptions']['websites']
        );
    }

    public function testSendsOnlyTextsThatAreTranslated(): void
    {
        $english = MountBuilder::create()->build()->getConfigJson();
        // An object also without any, that's what the app reads
        $this->assertStringContainsString('"i18n":{}', $english);

        $german = MountBuilder::create()->withTranslations(['Settings' => 'Einstellungen'])->build()->getConfigJson();
        $this->assertSame(['Settings' => 'Einstellungen'], $this->config($german)['i18n']);
    }

    private function manageJson(): string
    {
        return MountBuilder::create()
            ->withGrants(['MageOS_Workflows::manage' => true])
            ->build()
            ->getConfigJson();
    }

    /**
     * @return array<string, mixed>
     */
    private function config(string $json): array
    {
        $config = json_decode($json, true);
        $this->assertTrue(is_array($config), 'getConfigJson must emit a JSON object');
        return $config;
    }
}
