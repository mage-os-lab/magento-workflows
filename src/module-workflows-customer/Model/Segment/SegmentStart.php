<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Segment;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\TriggerSourceInterface;
use MageOS\Workflows\Model\Trigger\TriggerFormInterface;

/** Direct starts, each specific to one segment and workflow. */
class SegmentStart implements TriggerSourceInterface, TriggerFormInterface
{
    public const JOINED = 'customer.segment_joined';
    public const LEFT = 'customer.segment_left';
    public const EVENTS = [self::JOINED, self::LEFT];

    public function __construct(
        private readonly SegmentAccess $access
    ) {
    }

    public function canFire(string $event): bool
    {
        return in_array($event, self::EVENTS, true) && $this->access->canRead();
    }

    public static function code(WorkflowInterface $workflow): ?string
    {
        if (!in_array($workflow->getTriggerRef(), self::EVENTS, true)
            || $workflow->getTriggerType() !== WorkflowInterface::TRIGGER_TYPE_EVENT
            || !in_array($workflow->getStatus(), [WorkflowInterface::STATUS_ENABLED, WorkflowInterface::STATUS_SHADOW], true)
            || $workflow->getEntityType() !== 'customer'
            || $workflow->getFanOut() || $workflow->getAggregation() !== null
        ) {
            return null;
        }
        $code = json_decode($workflow->getDefinition(), true)['trigger_config']['segment'] ?? null;
        return is_string($code) && $code !== '' ? $code : null;
    }

    public function getForm(): array
    {
        $summary = (string) __('Saved customer segment');
        return [
            'fields' => [[
                'name' => 'segment',
                'type' => 'select',
                'label' => (string) __('Customer segment'),
                'required' => true,
                'help' => (string) __(
                    'Checked every five minutes. The first check after switching on records the current members without starting any runs.'
                ),
            ]],
            'summary' => $summary,
            'summaryOne' => $summary,
        ];
    }
}
