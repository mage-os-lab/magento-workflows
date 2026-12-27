<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

/**
 * Staff may check stock without needing access to order amounts.
 */
class InventoryPreview extends AbstractReportPreview
{
    public const ACTION = 'data.inventory_report';
    protected const READ_PERMISSION = 'Magento_Catalog::products';
    protected const SOURCE = 'data.find_stock';
    protected const REPORTS = ['inventory' => [self::ACTION, ['report_mode', 'query', ...self::RANKING]]];

    /**
     * @inheritDoc
     */
    protected function present(array $output, array $config, string $kind): array
    {
        return $this->groups($output, $config, 'quantity');
    }
}
