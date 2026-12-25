<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Controller\Adminhtml\Tag;

use Magento\Framework\Phrase;

/**
 * POST id, or the selection of the list
 */
class Delete extends AbstractChange
{
    /**
     * @inheritDoc
     */
    protected function change(): Phrase
    {
        $count = $this->tagCatalog->delete($this->getTagIds());

        return $count === 1 ? __('1 tag deleted.') : __('%1 tags deleted.', $count);
    }
}
