<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Segment;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\TriggerSourceInterface;
use MageOS\Workflows\Model\Trigger\TriggerSuggestionInterface;

/** Direct starts, each specific to one segment and workflow. */
class SegmentStart implements TriggerSourceInterface, TriggerSuggestionInterface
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

    public function describeSuggestion(): string
    {
        return <<<'TEXT'
# Customer segments
For joining or entering a segment use {"type":"event","ref":"customer.segment_joined","record":"customer"}.
For leaving use customer.segment_left. Both are supported, including for a named segment. One run per change.
Existing members do not start runs on activation. A customer who leaves and returns can qualify again.
Do not substitute account changes, another lookup or a schedule. Never promise once per lifetime in the
title, summary or message. Name the event, for example "Email the team when a buyer joins the segment".
The merchant chooses a saved segment or reviews a new one locally. Omit trigger.config. Never pick an ID.
If the merchant described the criteria, also suggest them outside the workflow in the top-level JSON field
"trigger_suggestion":{"segment":{"match":"all","rules":[{"field":"orders","operator":"gte","value":"2"}]}}.
Use match "all" or "any". orders (non-canceled), spent (paid after refunds in the website currency) use gte, lte or eq.
registered and last_order use within (last N days) or before (at least N days ago). last_order also allows never.
country uses eq with a two-letter billing country code. birthday uses today. Leave value empty for never and today.
Use strings for values. Do not guess missing criteria, names, account groups, currencies or websites.
Suggest rules for both joining and leaving. "Leaves the segment of shoppers inactive for at least 90 days"
means customer.segment_left with a last_order before 90 suggestion. Keep the segment's original rule.
For a named segment without rules omit trigger_suggestion. The editor asks for the segment and recipient.
Use an empty open_points list for those choices. Do not claim a segment was saved.
Keep messages simple. Omit customer details unless requested. Never insert trigger.lifetime_sales,
trigger.avg_order_value or trigger.orders_count as segment figures. They can span several websites,
and lifetime_sales is a gross total before refunds. Describe the change in membership instead.
To check a segment inside a different flow use data.customer_segment with
no segment setting and branch on steps.<key>.is_member.
TEXT;
    }

    public function suggestion(mixed $value): ?array
    {
        $segment = is_array($value) ? ($value['segment'] ?? null) : null;
        if (!is_array($segment) || !is_string($segment['match'] ?? null) || !is_array($segment['rules'] ?? null)
            || !$this->access->canRead()
        ) {
            return null;
        }
        try {
            $rules = Segment::normalizeRules($segment['match'], $segment['rules']);
        } catch (LocalizedException) {
            return null;
        }
        // A group ID is specific to one shop. Only the merchant may choose it.
        if (in_array('group', array_column($rules, 'field'), true)) {
            return null;
        }
        return ['segment' => ['match' => $segment['match'], 'rules' => $rules]];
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
                    'Membership is checked every five minutes. Changes that reverse between checks can be missed.'
                ),
            ]],
            'summary' => $summary,
            'summaryOne' => $summary,
        ];
    }
}
