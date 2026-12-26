<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCatalog\Model\Product;

use Magento\Catalog\Model\Product;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\WorkflowsCatalog\Plugin\ConfigurableVariantsPlugin;

/** A change of start must not silently retarget a variant step to its parent. */
class WebsiteTargetCheck implements CheckInterface
{
    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        if (!$subject->isEnabled()) {
            return [];
        }
        $messages = [];
        foreach ($subject->getDefinition()?->getSteps() ?? [] as $key => $step) {
            if (($step['action'] ?? '') !== 'product.assign_websites') {
                continue;
            }
            $config = $step['config'] ?? [];
            $target = $config['target'] ?? 'product';
            $problem = match (true) {
                $target === 'variant' && !$this->isVariantStart($subject) =>
                    __('Choose Product Variant Added or Product Variant Removed to use the changed variant.'),
                $target === 'with_variants' && ($config['mode'] ?? 'add') !== 'add' =>
                    __('You can only include all variants when adding to websites.'),
                default => null,
            };
            if ($problem !== null) {
                $messages[] = ValidationMessage::error(
                    'PRODUCT_WEBSITE_TARGET',
                    (string) $problem,
                    (string) $key,
                    field: 'target'
                );
            }
        }
        return $messages;
    }

    private function isVariantStart(ValidationSubject $subject): bool
    {
        return $subject->getTriggerType() === WorkflowInterface::TRIGGER_TYPE_EVENT
            && $subject->getEntityType() === Product::ENTITY
            && !$subject->getFanOut()
            && in_array($subject->getTriggerRef(), [
                ConfigurableVariantsPlugin::EVENT_ADDED,
                ConfigurableVariantsPlugin::EVENT_REMOVED,
            ], true);
    }
}
