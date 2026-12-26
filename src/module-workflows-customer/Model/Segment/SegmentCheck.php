<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCustomer\Model\Segment;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\Check\CompletenessCheck;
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
        if ($definition === null) {
            return [];
        }
        $messages = [];
        if (array_intersect(SegmentStart::EVENTS, $definition->getWaitEvents())) {
            $messages[] = ValidationMessage::error(
                'SEGMENT_WAIT',
                (string) __('A segment change can start a workflow. It cannot resume a wait step.')
            );
        }
        if ($subject->getTriggerType() === WorkflowInterface::TRIGGER_TYPE_EVENT
            && in_array($subject->getTriggerRef(), SegmentStart::EVENTS, true)
        ) {
            $config = $definition->getTriggerConfig();
            if ($subject->getEntityType() !== 'customer' || $subject->getFanOut()
                || $context->getWorkflowKind() === ValidationContext::KIND_AGGREGATED
                || array_diff_key($config, ['segment' => true])
            ) {
                $messages[] = ValidationMessage::error(
                    'SEGMENT_START',
                    (string) __('Start a separate run for each customer in the selected segment.')
                );
            }
            $problem = $this->selection($subject, $config['segment'] ?? null, null);
            if ($problem !== null) {
                $messages[] = $problem;
            }
        }
        if (!$subject->isEnabled()) {
            return $messages;
        }
        foreach ($definition->getSteps() as $key => $step) {
            if (($step['action'] ?? '') !== 'data.customer_segment') {
                continue;
            }
            $problem = $this->selection($subject, $step['config']['segment'] ?? null, (string) $key);
            if ($problem !== null) {
                $messages[] = $problem;
            }
        }
        return $messages;
    }

    /**
     * An empty choice belongs to the merchant. It still blocks activation. An invalid reference
     * or missing permission must not be treated as an invitation to select a segment.
     */
    private function selection(ValidationSubject $subject, mixed $code, ?string $step): ?ValidationMessage
    {
        try {
            $this->access->resolve($code, $subject->getWebsiteIds());
            return null;
        } catch (LocalizedException $error) {
            $reason = $step === null ? 'SEGMENT_START' : 'SEGMENT_UNAVAILABLE';
            if (($code === '' || $code === null) && $this->access->canRead()) {
                $reason = CompletenessCheck::CODE_STEP_INCOMPLETE;
            }
            return $subject->isEnabled()
                ? ValidationMessage::error($reason, $error->getMessage(), $step, field: 'segment')
                : ValidationMessage::warning($reason, $error->getMessage(), $step, field: 'segment');
        }
    }
}
