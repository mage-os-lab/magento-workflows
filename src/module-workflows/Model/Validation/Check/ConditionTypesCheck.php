<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Rule\ConditionTypeResolver;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * Every condition in the workflow must be loadable on this installation.
 * Magento drops unknown conditions while loading a tree, and a tree without
 * conditions always matches, so an unknown type is an error in every context.
 */
class ConditionTypesCheck implements CheckInterface
{
    public const CODE_CONDITION_UNKNOWN = 'CONDITION_UNKNOWN';

    public function __construct(
        private readonly ConditionTypeResolver $typeResolver
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $messages = $this->checkTree($subject->getConditionsSerialized());
        foreach ($subject->getDefinition()?->getSteps() ?? [] as $stepKey => $step) {
            $stepKey = (string) $stepKey;
            if (($step['type'] ?? null) === Definition::STEP_BRANCH) {
                array_push($messages, ...$this->checkTree($step['conditions_serialized'] ?? null, $stepKey));
            }
            if (($step['type'] ?? null) !== Definition::STEP_SWITCH) {
                continue;
            }
            foreach ((array) ($step['cases'] ?? []) as $case) {
                if (is_array($case)) {
                    array_push($messages, ...$this->checkTree(
                        $case['conditions_serialized'] ?? null,
                        $stepKey,
                        'case:' . (string) ($case['key'] ?? '')
                    ));
                }
            }
        }
        return $messages;
    }

    /**
     * @return ValidationMessage[]
     */
    private function checkTree(mixed $serialized, ?string $stepKey = null, ?string $edge = null): array
    {
        $tree = is_string($serialized) ? json_decode($serialized, true) : null;
        if (!is_array($tree) || $tree === []) {
            return []; // empty or malformed: ConditionsShapeCheck's concern
        }
        $messages = [];
        foreach ($this->typeResolver->findUnknownTypes($this->typeResolver->normalizeTree($tree)) as $type) {
            $messages[] = ValidationMessage::error(
                self::CODE_CONDITION_UNKNOWN,
                (string) __(
                    'A condition is not available in this shop: "%1". Remove it, or install the extension it belongs to.',
                    $type
                ),
                $stepKey,
                $edge
            );
        }
        return $messages;
    }
}
