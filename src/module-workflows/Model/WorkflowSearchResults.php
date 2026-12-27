<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model;

use Magento\Framework\Api\SearchResults;
use MageOS\Workflows\Api\Data\WorkflowSearchResultsInterface;

class WorkflowSearchResults extends SearchResults implements WorkflowSearchResultsInterface
{
}
