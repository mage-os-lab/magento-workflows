<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsImportSuppression\Plugin;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\ImportExport\Model\Import;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;

/**
 * Keeps workflows silent while products, customers or other data are imported with
 * Magento's import. 100,000 changed products would start as many runs.
 *
 * Can be turned off with mageos_workflows/general/suppress_bulk_imports. A module
 * of its own, so that MageOS_Workflows doesn't need Magento_ImportExport.
 */
class SuppressWorkflowsDuringImport
{
    public const CONFIG_SUPPRESS_BULK_IMPORTS = 'mageos_workflows/general/suppress_bulk_imports';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function aroundImportSource(Import $subject, callable $proceed): bool
    {
        if (!$this->scopeConfig->isSetFlag(self::CONFIG_SUPPRESS_BULK_IMPORTS)) {
            return $proceed();
        }

        return WorkflowSuppression::scope($proceed);
    }
}
