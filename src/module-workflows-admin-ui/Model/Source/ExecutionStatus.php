<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\WorkflowsAdminUi\Model\Execution\RunState;
use MageOS\WorkflowsAdminUi\Model\OptionLabel;

/**
 * The one list of words for the status of runs and steps, see RunState
 */
class ExecutionStatus implements OptionSourceInterface
{
    /**
     * @param string $state see RunState
     */
    public static function getLabel(string $state): string
    {
        return match ($state) {
            // Told apart when the run is described, so nobody can filter by them
            RunState::NOTHING => (string) __('Nothing to do'),
            RunState::PARTLY => (string) __('Done, with errors'),
            default => OptionLabel::resolve(new self(), $state),
        };
    }

    /**
     * @inheritDoc
     *
     * @return array<int, array<string, mixed>>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => RunState::DECISION, 'label' => __('Needs a decision')],
            ['value' => WorkflowExecutionInterface::STATUS_FAILED, 'label' => __('Failed')],
            ['value' => RunState::RETRYING, 'label' => __('Trying again')],
            ['value' => WorkflowExecutionInterface::STATUS_PENDING, 'label' => __('Queued')],
            ['value' => WorkflowExecutionInterface::STATUS_RUNNING, 'label' => __('Running')],
            ['value' => WorkflowExecutionInterface::STATUS_WAITING, 'label' => __('Waiting')],
            ['value' => WorkflowExecutionInterface::STATUS_COMPLETE, 'label' => __('Done')],
            ['value' => WorkflowExecutionInterface::STATUS_CANCELLED, 'label' => __('Canceled')],
            ['value' => WorkflowExecutionInterface::STATUS_SKIPPED, 'label' => __('Skipped')],
        ];
    }
}
