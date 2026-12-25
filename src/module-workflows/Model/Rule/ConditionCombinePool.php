<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

use Magento\Framework\ObjectManagerInterface;
use Magento\Rule\Model\Condition\Combine;

/**
 * DI-registered map entity_type => root combine class — the generalization
 * of salesrule/catalogrule's hardcoded getConditionsInstance()
 * (docs/06-conditions.md). Extensions register additional entity types by
 * appending to the `combines` argument in di.xml.
 */
class ConditionCombinePool
{
    /**
     * The ObjectManager is used directly (instead of per-class factories)
     * because combine class names are dynamic data from the DI map — this
     * mirrors how the core rule module itself instantiates condition classes
     * by name (\Magento\Rule\Model\ConditionFactory).
     *
     * @param array<string, string> $combines entity_type => combine class name
     */
    public function __construct(
        private readonly ObjectManagerInterface $objectManager,
        private readonly array $combines = []
    ) {
    }

    /**
     * Combine class name for the entity type, null when no domain pack has
     * registered one — the non-throwing lookup consumers use to OFFER a
     * cross-entity subtree only when the owning pack is installed (e.g. the
     * sales pack's Order/Quote combines offering the Customer subtree).
     */
    public function getCombineClass(string $entityType): ?string
    {
        return $this->combines[$entityType] ?? null;
    }

    /**
     * Create a fresh root combine for the entity type. Always a new instance:
     * combines are stateful (children, aggregator) and never shareable.
     *
     * @throws \InvalidArgumentException on unknown entity type or invalid class
     */
    public function getCombine(string $entityType): Combine
    {
        $class = $this->combines[$entityType] ?? null;
        if ($class === null) {
            throw new \InvalidArgumentException(
                sprintf('No workflow condition combine registered for entity type "%s"', $entityType)
            );
        }
        $combine = $this->objectManager->create($class);
        if (!$combine instanceof Combine) {
            throw new \InvalidArgumentException(
                sprintf('Workflow condition combine "%s" for entity type "%s" must extend %s', $class, $entityType, Combine::class)
            );
        }
        return $combine;
    }
}
