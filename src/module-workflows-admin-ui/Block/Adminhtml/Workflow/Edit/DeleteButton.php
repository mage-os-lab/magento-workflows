<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml\Workflow\Edit;

use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;

/**
 * Absent on the new-workflow form (an empty button-data array is how a
 * ButtonProvider opts out — see Magento\Ui\Component\Control\Container).
 */
class DeleteButton extends GenericButton implements ButtonProviderInterface
{
    /**
     * @return array<string, mixed>
     */
    public function getButtonData(): array
    {
        $workflowId = $this->getWorkflowId();
        if ($workflowId === null) {
            return [];
        }

        $deleteUrl = $this->getUrl('mageos_workflows/workflow/delete', ['workflow_id' => $workflowId]);
        $message = __('Delete this workflow? You can\'t undo this.');

        return [
            'label' => __('Delete'),
            'class' => 'delete',
            // With "data" it is sent as a POST, which deleting needs
            'on_click' => sprintf(
                'deleteConfirm(%s, %s, {"data": {}});',
                json_encode((string) $message, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP),
                json_encode($deleteUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES)
            ),
            'sort_order' => 20,
        ];
    }
}
