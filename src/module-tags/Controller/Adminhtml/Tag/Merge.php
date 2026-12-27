<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Controller\Adminhtml\Tag;

use Magento\Framework\Phrase;

/**
 * POST name, and the selection of the list
 */
class Merge extends AbstractChange
{
    /**
     * @inheritDoc
     */
    protected function change(): Phrase
    {
        $tagIds = $this->getTagIds();
        $count = count($tagIds);
        $name = $this->tagCatalog->merge($tagIds, $this->getName());

        return $count === 1 ? __('1 tag became "%1".', $name) : __('%1 tags became "%2".', $count, $name);
    }
}
