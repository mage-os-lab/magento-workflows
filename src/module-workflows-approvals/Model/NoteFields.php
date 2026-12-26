<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use MageOS\Workflows\Model\Definition\Definition;

/**
 * The fields for notes about a decision: one that later steps pass on, if there are any, and one
 * for the team. Each says who will read it.
 */
class NoteFields
{
    public const NOTE = 'note';
    public const INTERNAL_NOTE = 'internal_note';

    public function __construct(
        private readonly NoteReaders $noteReaders
    ) {
    }

    /**
     * @param string|null $decision DecisionEffects::APPROVED or REJECTED, null for a form with both buttons
     * @return array<int, array{name: string, label: string, hint: string, isNeededToReject: bool}>
     */
    public function get(Definition $definition, string $stepKey, string $entityType, ?string $decision = null): array
    {
        $readers = [];
        foreach ([DecisionEffects::APPROVED, DecisionEffects::REJECTED] as $way) {
            $readers[$way] = $decision === null || $decision === $way
                ? $this->noteReaders->get($definition, $stepKey, $way)
                : [];
        }
        $all = array_merge(...array_values($readers));
        $isNeeded = $decision !== DecisionEffects::APPROVED && $definition->hasStep($stepKey)
            && !empty($definition->getStep($stepKey)['config']['reject_needs_note']);

        $fields = $all === [] ? [] : [[
            'name' => self::NOTE,
            'label' => (string) (in_array(NoteReaders::CUSTOMER, $all, true)
                ? __('Note for the customer')
                : __('Note for the next steps')),
            'hint' => $this->getHint($readers, $decision === null),
            'isNeededToReject' => $isNeeded && $readers[DecisionEffects::REJECTED] !== [],
        ]];
        $fields[] = [
            'name' => self::INTERNAL_NOTE,
            'label' => (string) __('Internal note'),
            'hint' => (string) ($entityType === 'sales_order'
                ? __('Only your team reads it, with the run and in the comments of the order.')
                : __('Only your team reads it, with the run.')),
            'isNeededToReject' => $isNeeded && $readers[DecisionEffects::REJECTED] === [],
        ];
        return $fields;
    }

    /**
     * @param array<string, string[]> $readers by decision
     */
    private function getHint(array $readers, bool $hasBothButtons): string
    {
        $texts = array_filter(array_map(static fn (array $ofDecision): string => implode(' ', array_map(
            static fn (string $reader): string => $reader === NoteReaders::CUSTOMER
                ? (string) __('The customer gets this text by email.')
                : $reader,
            $ofDecision
        )), $readers));

        return match (true) {
            !$hasBothButtons || count($texts) === 2 && count(array_unique($texts)) === 1 => (string) reset($texts),
            default => implode(' ', array_map(
                static fn (string $decision, string $text): string => (string) ($decision === DecisionEffects::APPROVED
                    ? __('If you approve: %1', $text)
                    : __('If you reject: %1', $text)),
                array_keys($texts),
                $texts
            )),
        };
    }
}
