<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Backend\Model\Auth\Session;
use MageOS\WorkflowsApprovals\Model\OpenDecisionCount;

/**
 * The number of open decisions at the entry "Approvals" of the menu. Magento keeps the menu for a
 * day, so the number comes with the page.
 */
class MenuBadge extends Template
{
    private ?int $count = null;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Session $authSession,
        private readonly OpenDecisionCount $openDecisionCount,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getCount(): int
    {
        $isDecider = $this->_authorization->isAllowed('MageOS_WorkflowsApprovals::approvals_view')
            && $this->_authorization->isAllowed('MageOS_WorkflowsApprovals::approvals_decide');

        return $this->count ??= $isDecider
            ? $this->openDecisionCount->get((int) $this->authSession->getUser()?->getId())
            : 0;
    }

    /**
     * For MageOS_WorkflowsApprovals/js/menu-badge
     */
    public function getConfig(): string
    {
        return (string) json_encode([
            'count' => $this->getCount(),
            'title' => $this->getCount() === 1
                ? __('1 question waits for your decision')
                : __('%1 questions wait for your decision', $this->getCount()),
        ], JSON_HEX_TAG);
    }

    /**
     * @inheritDoc
     */
    protected function _toHtml()
    {
        return $this->getCount() === 0 ? '' : parent::_toHtml();
    }
}
