<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml\Workflow\Edit;

use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;
use MageOS\WorkflowsAdminUi\Block\Adminhtml\Workflow\RunNowModal;

/**
 * Opens the dialog of RunNowModal, see run-now-modal.js
 */
class RunNowButton extends GenericButton implements ButtonProviderInterface
{
    /**
     * @return array<string, mixed>
     */
    public function getButtonData(): array
    {
        if ($this->getWorkflowId() === null || !$this->isAllowed(RunNowModal::ACL_MANUAL_RUN)) {
            return [];
        }

        return [
            'label' => __('Run now'),
            'class' => 'action-secondary',
            'on_click' => $this->getOnClick(),
            'sort_order' => 40,
        ];
    }

    private function getOnClick(): string
    {
        return sprintf("jQuery('#%s').trigger('mageos:open-run-now');", RunNowModal::CONTAINER_ID);
    }
}
