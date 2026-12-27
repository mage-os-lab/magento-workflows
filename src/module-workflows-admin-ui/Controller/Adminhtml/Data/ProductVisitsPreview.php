<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

/**
 * Product view reports have their own permission. The request never takes
 * search conditions on individual visitors, products or account identifiers.
 */
class ProductVisitsPreview extends AbstractReportPreview
{
    public const ACTION = 'data.product_visits';
    protected const READ_PERMISSION = 'Magento_Reports::viewed';
    protected const REPORTS = [
        'visits' => [self::ACTION, [
            'report_mode', 'query', 'group_by', 'sort', 'direction', 'limit', 'period', 'from', 'to', 'audience',
        ]],
    ];

    /**
     * @inheritDoc
     */
    protected function present(array $output, array $config, string $kind): array
    {
        return $this->groups($output, $config, 'visits');
    }
}
