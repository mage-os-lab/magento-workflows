<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Block\Adminhtml;

use Magento\Backend\Block\Template;
use MageOS\Tags\Model\RecordPermission;
use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\ResourceModel\Tag;

/**
 * The tags of the order, customer or product on its page. Layout arguments:
 * record_type, and id_param with the name of the ID in the URL.
 */
class TagEditor extends Template
{
    /** Tags for a product that isn't saved yet, see SaveNewProductTagsObserver */
    public const FORM_FIELD = 'mageos_tags';

    /**
     * @var string
     */
    protected $_template = 'MageOS_Tags::tag-editor.phtml';

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Template\Context $context,
        private readonly RecordPermission $permission,
        private readonly Tag $tag,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return array<string, mixed> for js/tag-editor.js
     */
    public function getEditorConfig(): array
    {
        $type = $this->getType();
        $recordId = $this->getRecordId();
        $config = [
            'tags' => $this->getTags(),
            'canChange' => $this->permission->canChange($type->value),
            'suggestUrl' => $this->getUrl('mageos_tags/record/suggest', ['type' => $type->value]),
        ];
        return $config + ($recordId > 0
            ? [
                'saveUrl' => $this->getUrl('mageos_tags/record/save'),
                'params' => ['type' => $type->value, 'id' => $recordId],
            ]
            : ['formField' => self::FORM_FIELD, 'formPart' => 'product_form']);
    }

    /**
     * @return string[]
     */
    public function getTags(): array
    {
        $recordId = $this->getRecordId();

        return $recordId > 0
            ? array_values($this->tag->getOfRecords($this->getType(), [$recordId])[$recordId] ?? [])
            : [];
    }

    /**
     * @inheritDoc
     */
    protected function _toHtml(): string
    {
        $type = $this->getType()->value;
        $isVisible = $this->permission->canChange($type)
            || ($this->permission->canView($type) && $this->getTags() !== []);

        // Only a product can get tags before it is saved
        return $isVisible && ($this->getRecordId() > 0 || $type === RecordType::Product->value)
            ? parent::_toHtml()
            : '';
    }

    private function getType(): RecordType
    {
        return RecordType::from((string) $this->getData('record_type'));
    }

    private function getRecordId(): int
    {
        return (int) $this->getRequest()->getParam((string) $this->getData('id_param'));
    }
}
