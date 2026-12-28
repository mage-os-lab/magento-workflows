<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Rule\Condition\RelatedEntity\Combine as RelatedEntityCombine;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * "There is no related record" can't have conditions of its own.
 *
 * "No customer with 3 orders" could mean that no customer has 3 orders or that there is
 * no customer at all. The second is what would be checked, so it would never match as
 * soon as there is any customer. That's an error and not a warning: nobody would notice.
 */
class RelationConditionsCheck implements CheckInterface
{
    public const CODE_NOT_EXISTS_WITH_CHILDREN = 'RELATION_NOT_EXISTS_WITH_CHILDREN';

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $messages = [];

        if ($this->treeHasNotExistsWithChildren($subject->getConditionsSerialized())) {
            $messages[] = $this->error(null);
        }

        $definition = $subject->getDefinition();
        if ($definition === null) {
            return $messages;
        }
        foreach ($definition->getSteps() as $stepKey => $step) {
            $stepKey = (string) $stepKey;
            $type = $step['type'] ?? null;
            if ($type === Definition::STEP_BRANCH
                && $this->treeHasNotExistsWithChildren($step['conditions_serialized'] ?? null)
            ) {
                $messages[] = $this->error($stepKey);
            }
            if ($type === Definition::STEP_SWITCH) {
                foreach ((array) ($step['cases'] ?? []) as $case) {
                    if (is_array($case)
                        && $this->treeHasNotExistsWithChildren($case['conditions_serialized'] ?? null)
                    ) {
                        $messages[] = $this->error($stepKey, 'case:' . (string) ($case['key'] ?? ''));
                    }
                }
            }
        }
        return $messages;
    }

    private function error(?string $stepKey, ?string $edge = null): ValidationMessage
    {
        return ValidationMessage::error(
            self::CODE_NOT_EXISTS_WITH_CHILDREN,
            (string) __(
                'A condition that asks if there are no related records can\'t have conditions of its own, because it '
                . 'would never fit. Ask if there are some instead, or remove the conditions below it.'
            ),
            $stepKey,
            $edge
        );
    }

    private function treeHasNotExistsWithChildren(mixed $conditionsSerialized): bool
    {
        if (!is_scalar($conditionsSerialized) || trim((string) $conditionsSerialized) === '') {
            return false;
        }
        $tree = json_decode((string) $conditionsSerialized, true);
        return is_array($tree) && $this->walk($tree);
    }

    /**
     * @param array<string, mixed> $node
     */
    private function walk(array $node): bool
    {
        $children = $node['conditions'] ?? null;
        $hasChildren = is_array($children) && $children !== [];

        if ($this->isRelatedEntity($node) && $this->isNotExists($node) && $hasChildren) {
            return true;
        }
        if (is_array($children)) {
            foreach ($children as $child) {
                if (is_array($child) && $this->walk($child)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function isRelatedEntity(array $node): bool
    {
        return ($node['type'] ?? null) === RelatedEntityCombine::class;
    }

    /**
     * NOT EXISTS is value 0 (EXISTS is 1). An absent value defaults to EXISTS,
     * so only an explicit falsey value forbids children.
     *
     * @param array<string, mixed> $node
     */
    private function isNotExists(array $node): bool
    {
        if (!array_key_exists('value', $node)) {
            return false;
        }
        $value = $node['value'];
        return $value === 0 || $value === false || $value === '0' || $value === 'false';
    }
}
