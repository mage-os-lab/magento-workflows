<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml\Workflow;

use MageOS\Workflows\Model\Template\TemplateSummary;
use MageOS\WorkflowsAdminUi\Block\Adminhtml\Template\Index;

/**
 * Instead of an empty list: what workflows are, and an easy way to the first one
 */
class Welcome extends Index
{
    private const SHOWN = 4;

    /** The first ones that work in this shop are shown */
    private const POPULAR = [
        'abandoned-cart-recovery-coupon',
        'low-stock-email',
        'product-review-triage',
        'hold-large-first-orders',
        'remind-unpaid-orders',
        'daily-sales-report',
        'tag-repeat-buyers',
    ];

    public function canCreate(): bool
    {
        return $this->_authorization->isAllowed('MageOS_Workflows::manage');
    }

    /**
     * @return TemplateSummary[]
     */
    public function getPopular(): array
    {
        $templates = [];
        foreach (array_merge(...array_values($this->getTopics())) as $summary) {
            $templates[$summary->getCode()] = $summary;
        }
        $popular = [];
        foreach (self::POPULAR as $code) {
            if (isset($templates[$code]) && $this->isCompatible($templates[$code])) {
                $popular[] = $templates[$code];
            }
        }
        return array_slice($popular, 0, self::SHOWN);
    }
}
