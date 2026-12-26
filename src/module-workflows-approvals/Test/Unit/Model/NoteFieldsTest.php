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
use MageOS\WorkflowsApprovals\Model\NoteFields;
use MageOS\WorkflowsApprovals\Model\NoteReaders;
use PHPUnit\Framework\TestCase;

/**
 * Whoever writes a note has to know who reads it
 */
class NoteFieldsTest extends TestCase
{
    /**
     * @param array<string, array<string, mixed>> $steps after a rejection, by title
     * @param array<string, mixed> $config
     */
    private function define(array $steps = [], array $config = []): Definition
    {
        $keys = array_keys($steps);
        $definition = ['schema' => 5, 'entry' => 'ask', 'steps' => ['ask' => [
            'type' => 'approval',
            'config' => $config + ['title' => 'OK?', 'timeout' => 'P1D'],
            'on_approved' => null, 'on_rejected' => $keys[0] ?? null, 'on_timeout' => null,
        ]], 'ui' => ['nodes' => []]];
        foreach ($steps as $key => $step) {
            $next = $keys[array_search($key, $keys, true) + 1] ?? null;
            $definition['steps'][$key] = ['type' => 'action', 'next' => $next] + $step;
            $definition['ui']['nodes'][$key]['title'] = ucfirst($key);
        }
        return Definition::fromArray($definition);
    }

    private function getFields(Definition $definition, ?string $decision = null): array
    {
        return (new NoteFields(new NoteReaders(new StepNames(new ActionPool(), new StubTriggerRegistry()))))->get($definition, 'ask', 'sales_order', $decision);
    }

    public function testOnlyForTheTeamWhenNoStepUsesTheNote(): void
    {
        $fields = $this->getFields($this->define([
            'comment' => ['action' => 'order.add_comment', 'config' => ['comment' => 'By {{ steps.ask.decided_by }}']],
        ]));

        $this->assertSame([NoteFields::INTERNAL_NOTE], array_column($fields, 'name'));
        $this->assertStringContainsString('Only your team reads it', $fields[0]['hint']);
    }

    public function testSaysThatTheCustomerGetsIt(): void
    {
        $definition = $this->define([
            'cancel' => ['action' => 'order.cancel', 'config' => []],
            'mail' => ['action' => 'notify.email', 'config' => [
                'to' => '{{ trigger.customer_email }}',
                'body' => 'The reason: {{ steps.ask.note | default: "none" }}',
            ]],
        ], ['reject_needs_note' => true]);

        [$forCustomer, $internal] = $this->getFields($definition);
        $this->assertSame('Note for the customer', $forCustomer['label']);
        $this->assertSame('If you reject: The customer gets this text by email.', $forCustomer['hint']);
        $this->assertSame([true, false], [$forCustomer['isNeededToReject'], $internal['isNeededToReject']]);

        // In the list, every answer has a dialog of its own
        $this->assertCount(1, $this->getFields($definition, DecisionEffects::APPROVED));
        $this->assertSame(
            'The customer gets this text by email.',
            $this->getFields($definition, DecisionEffects::REJECTED)[0]['hint']
        );
    }

    public function testNamesOtherReaders(): void
    {
        [$field] = $this->getFields($this->define([
            'mail' => ['action' => 'notify.email', 'config' => ['to' => 'ben@example.com', 'body' => '{{ steps.ask.note }}']],
            'slack' => ['action' => 'slack.send', 'config' => ['text' => '{% if steps.ask.note %}{{ steps.ask.note }}{% endif %}']],
        ]), DecisionEffects::REJECTED);

        $this->assertSame('Note for the next steps', $field['label']);
        $this->assertSame('ben@example.com gets this text by email. The step "Slack" uses this text.', $field['hint']);
    }

    public function testTheNoteOfAnotherQuestionIsAnotherNote(): void
    {
        $this->assertCount(1, $this->getFields($this->define([
            'mail' => ['action' => 'notify.email', 'config' => ['to' => 'a@example.com', 'body' => '{{ steps.ask_2.note }}']],
        ])));
    }
}
