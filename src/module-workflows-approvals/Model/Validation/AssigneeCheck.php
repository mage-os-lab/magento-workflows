<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model\Validation;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\WorkflowsApprovals\Model\PossibleDeciders;

/**
 * Whether the person or role that has to decide exists and has the permission. Nobody else
 * could decide, so every run would wait until its time is up.
 */
class AssigneeCheck implements CheckInterface
{
    public const CODE_NOBODY_CAN_DECIDE = 'APPROVAL_NOBODY_CAN_DECIDE';

    public function __construct(
        private readonly PossibleDeciders $deciders
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        // One that is off, for example an imported one, can wait for its role or person
        if (!$subject->isEnabled()) {
            return [];
        }
        $messages = [];
        foreach ($subject->getDefinition()?->getSteps() ?? [] as $stepKey => $step) {
            if (($step['type'] ?? null) !== Definition::STEP_APPROVAL) {
                continue;
            }
            $person = (string) ($step['config']['assignee_user'] ?? '');
            $role = (string) ($step['config']['assignee_role'] ?? '');
            $isMissing = match (true) {
                $person !== '' => !isset($this->deciders->getPeople()[$person]),
                $role !== '' => !in_array(mb_strtolower($role), array_map(
                    mb_strtolower(...),
                    $this->deciders->getRoles()
                ), true),
                default => false,
            };
            if ($isMissing) {
                $messages[] = ValidationMessage::error(
                    self::CODE_NOBODY_CAN_DECIDE,
                    (string) ($person !== ''
                        ? __('"%1" can\'t decide: this user doesn\'t exist, is switched off or doesn\'t have the '
                            . 'permission "Approve and Reject".', $person)
                        : __('Nobody with the role "%1" can decide: the role doesn\'t exist or doesn\'t have the '
                            . 'permission "Approve and Reject".', $role)),
                    (string) $stepKey,
                    field: $person !== '' ? 'assignee_user' : 'assignee_role'
                );
            }
        }
        return $messages;
    }
}
