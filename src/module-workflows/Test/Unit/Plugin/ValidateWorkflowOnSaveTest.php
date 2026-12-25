<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Plugin;

use Magento\Framework\Exception\AuthorizationException;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationContextResolver;
use MageOS\Workflows\Model\Validation\ValidationResultRegistry;
use MageOS\Workflows\Model\Validation\WorkflowValidator;
use MageOS\Workflows\Plugin\ValidateWorkflowOnSave;
use MageOS\Workflows\Test\Unit\Stub\InMemoryWorkflows;
use MageOS\Workflows\Test\Unit\Stub\StubAuthorization;
use MageOS\Workflows\Test\Unit\Stub\StubSecretReferences;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Every way to save a workflow goes through this plugin
 */
class ValidateWorkflowOnSaveTest extends TestCase
{
    private const OFF = WorkflowInterface::STATUS_DISABLED;
    private const ON = WorkflowInterface::STATUS_ENABLED;
    private const TRIAL = WorkflowInterface::STATUS_SHADOW;
    private const PAUSED = WorkflowInterface::STATUS_SUSPENDED;

    public function testOnlyThePermissionToTurnOnLetsAUserDoSo(): void
    {
        foreach ([[null, self::ON], [self::OFF, self::ON], [self::ON, self::OFF], [self::TRIAL, self::ON],
            [self::PAUSED, self::ON], [self::ON, self::TRIAL]] as [$from, $to]) {
            $this->assertFalse($this->mayChange($from, $to, false), "$from to $to without the permission");
            $this->assertTrue($this->mayChange($from, $to, true), "$from to $to with the permission");
        }
        foreach ([[null, self::OFF], [null, self::TRIAL], [self::OFF, self::TRIAL], [self::ON, self::ON]] as $change) {
            $this->assertTrue($this->mayChange($change[0], $change[1], false), implode(' to ', $change));
        }
    }

    public function testCommandsDontNeedAPermission(): void
    {
        $this->assertTrue($this->mayChange(self::OFF, self::ON, false, ValidationContext::MODE_SYSTEM));
    }

    private function mayChange(
        ?int $from,
        int $to,
        bool $mayEnable,
        string $mode = ValidationContext::MODE_ADMIN_CONTEXT
    ): bool {
        return $this->maySave(['status' => $to], $from === null ? null : ['status' => $from], $mayEnable, true, $mode);
    }

    public function testANewReferenceToAStoredKeyNeedsAPermission(): void
    {
        $with = ['definition' => '{"steps":{"a":{"config":{"url":"https://x.test/?k={{ secrets.api }}"}}}}'];
        $two = ['definition' => str_replace('secrets.api', 'secrets.erp', $with['definition'])];

        $this->assertFalse($this->maySave($with, null, true, false), 'new workflow');
        $this->assertFalse($this->maySave($with, [], true, false), 'new in this workflow');
        $this->assertFalse($this->maySave($two, $with, true, false), 'another key');
        $elsewhere = ['definition' => str_replace('x.test', 'y.test', $with['definition'])];
        $this->assertFalse($this->maySave($elsewhere, $with, true, false), 'the same key, sent somewhere else');
        $this->assertTrue($this->maySave($with + ['name' => 'New'], $with, true, false), 'it was there before');
        $this->assertTrue($this->maySave([], $with, true, false), 'removed');
        $this->assertTrue($this->maySave($with, [], true, true));
        $this->assertTrue($this->maySave($with, [], true, false, ValidationContext::MODE_SYSTEM));
        // Somebody who may put it into the draft, somebody else turns it on
        $this->assertTrue($this->maySave($with, [], true, false, draft: $with));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $stored
     * @param array<string, mixed>|null $draft
     */
    private function maySave(
        array $data,
        ?array $stored,
        bool $mayEnable,
        bool $maySecrets,
        string $mode = ValidationContext::MODE_ADMIN_CONTEXT,
        ?array $draft = null
    ): bool {
        $store = new InMemoryWorkflows();
        if ($draft !== null) {
            $store->draftResource()->save(1, $draft, 1, '2026-01-01 00:00:00', 'ann');
        }
        $workflow = $store->workflow();
        $default = ['status' => self::OFF, 'definition' => '{}', 'trigger_type' => 'event', 'trigger_ref' => 'x',
            'entity_type' => 'sales_order'];
        $workflow->setData($data + $default);
        if ($stored !== null) {
            $workflow->setData('workflow_id', 1);
            $store->rows[1] = $stored + ['workflow_id' => 1] + $default;
        }
        $plugin = new ValidateWorkflowOnSave(
            new WorkflowValidator(new StepNames(new ActionPool(), new StubTriggerRegistry())),
            new class ($mode) extends ValidationContextResolver {
                public function __construct(private readonly string $mode)
                {
                }

                public function resolve(): ValidationContext
                {
                    return new ValidationContext($this->mode);
                }
            },
            $store->factory(),
            $store->resource(),
            new ValidationResultRegistry(),
            new NullLogger(),
            new StubAuthorization($mayEnable ? [] : ['MageOS_Workflows::enable']),
            new StubSecretReferences($maySecrets, [], $mode),
            $store->draftResource()
        );
        try {
            $plugin->beforeSave($store->repository(), $workflow);
            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }
}
