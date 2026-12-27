<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Controller\Adminhtml\Tag;

use Magento\Framework\Phrase;

/**
 * POST id, name
 */
class Rename extends AbstractChange
{
    /**
     * @inheritDoc
     */
    protected function change(): Phrase
    {
        $name = $this->tagCatalog->rename((int) $this->getRequest()->getParam('id'), $this->getName());

        return __('The tag is now called "%1".', $name);
    }
}
