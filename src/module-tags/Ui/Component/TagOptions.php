<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Ui\Component;

use Magento\Framework\Data\OptionSourceInterface;
use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\ResourceModel\Tag;

/**
 * The choices of the filter "Tags"
 */
class TagOptions implements OptionSourceInterface
{
    private readonly RecordType $type;

    public function __construct(
        private readonly Tag $tag,
        string $recordType
    ) {
        $this->type = RecordType::from($recordType);
    }

    /**
     * @return array<int, array<string, bool|string>>
     */
    public function toOptionArray(): array
    {
        $options = [];
        foreach ($this->tag->getUsed($this->type) as $tagId => $name) {
            // "${ ... }" in a name is text, not a template
            $options[] = ['value' => (string) $tagId, 'label' => $name, '__disableTmpl' => true];
        }
        return $options;
    }
}
