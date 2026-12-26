<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Unit\Model;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\WorkflowsApprovals\Model\DecisionEffects;
use PHPUnit\Framework\TestCase;

class DecisionEffectsTest extends TestCase
{
    public function testNamesTheNextSteps(): void
    {
        $this->assertSame('Cancel the order, order.email', $this->effect(DecisionEffects::APPROVED));
        $this->assertSame('nothing else happens', $this->effect(DecisionEffects::EXPIRED));
    }

    public function testDoesNotPromiseWhatDependsOnAConditionOrIsFarAway(): void
    {
        $this->assertSame('Check a condition, and so on', $this->effect(DecisionEffects::REJECTED));
        $this->assertSame('a, b, c, d and more', $this->effect(DecisionEffects::APPROVED, 'long'));
    }

    public function testAnUnknownStepHasNoEffect(): void
    {
        $this->assertSame('nothing else happens', $this->effect(DecisionEffects::APPROVED, 'gone'));
    }

    private function effect(string $decision, string $stepKey = 'ask'): string
    {
        $action = static fn (string $code, ?string $next): array => [
            'type' => 'action', 'action' => $code, 'config' => [], 'next' => $next,
        ];
        $ask = static fn (?string $approved, ?string $rejected): array => [
            'type' => 'approval', 'config' => ['title' => 'Cancel?', 'timeout' => 'P1D'],
            'on_approved' => $approved, 'on_rejected' => $rejected, 'on_timeout' => 'end',
        ];
        $definition = Definition::fromJson((string) json_encode([
            'schema' => 5,
            'entry' => 'long',
            'steps' => [
                'long' => $ask('s1', 'ask'),
                's1' => $action('a', 's2'), 's2' => $action('b', 's3'), 's3' => $action('c', 's4'),
                's4' => $action('d', 's5'), 's5' => $action('e', 'end'),
                'ask' => $ask('cancel', 'check'),
                'cancel' => $action('order.cancel', 'mail'),
                'mail' => $action('order.email', 'end'),
                'check' => [
                    'type' => 'branch', 'conditions_serialized' => '{"type":"x"}',
                    'on_true' => 'end', 'on_false' => 'end',
                ],
                'end' => ['type' => 'stop'],
            ],
            'ui' => ['nodes' => ['cancel' => ['title' => 'Cancel the order']]],
        ]));
        $names = new StepNames(new ActionPool(), new StubTriggerRegistry());

        return (new DecisionEffects($names))->get($definition, $stepKey, $decision);
    }
}
