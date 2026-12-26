<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCustomer\Model\Segment;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/** A draft can be incomplete. An enabled workflow needs a segment on one of its websites. */
class SegmentCheck implements CheckInterface
{
    public function __construct(
        private readonly SegmentAccess $access
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $definition = $subject->getDefinition();
        if (!$subject->isEnabled() || $definition === null) {
            return [];
        }
        $messages = [];
        foreach ($definition->getSteps() as $key => $step) {
            if (($step['action'] ?? '') !== 'data.customer_segment') {
                continue;
            }
            try {
                $this->access->resolve($step['config']['segment'] ?? null, $subject->getWebsiteIds());
            } catch (LocalizedException $error) {
                $messages[] = ValidationMessage::error(
                    'SEGMENT_UNAVAILABLE',
                    $error->getMessage(),
                    (string) $key,
                    field: 'segment'
                );
            }
        }
        return $messages;
    }
}
