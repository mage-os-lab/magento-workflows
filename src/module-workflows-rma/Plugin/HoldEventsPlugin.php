<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Plugin;

use Magento\Framework\Controller\ResultInterface;
use MageOS\RMA\Controller\Adminhtml\Rma\Save;
use MageOS\WorkflowsRma\Model\ReturnEvents;

/**
 * The admin saves a new return first and its items afterwards. Without this,
 * workflows would see a return without items.
 */
class HoldEventsPlugin
{
    public function __construct(
        private readonly ReturnEvents $returnEvents
    ) {
    }

    public function aroundExecute(Save $subject, callable $proceed): ResultInterface
    {
        return $this->returnEvents->hold($proceed);
    }
}
