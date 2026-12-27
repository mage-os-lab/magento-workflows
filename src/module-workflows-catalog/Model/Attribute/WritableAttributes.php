<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Attribute;

use Magento\Eav\Api\AttributeRepositoryInterface;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * The attributes of one entity type (product or category) that workflows may
 * write. Used by the actions and by the pickers, so both agree.
 */
class WritableAttributes
{
    private const CODE_PATTERN = '/^[a-zA-Z0-9_]+$/';

    /** Values that are more than a text in one table row */
    private const COMPLEX_INPUTS = ['gallery', 'media_image', 'image', 'weee'];

    /**
     * @param string[] $deniedAttributes lower-case attribute codes that may never be written (di.xml)
     */
    public function __construct(
        private readonly AttributeRepositoryInterface $attributeRepository,
        private readonly string $entityType,
        private readonly array $deniedAttributes = []
    ) {
    }

    /**
     * @throws LocalizedException when workflows can't write this attribute
     */
    public function get(string $attributeCode): Attribute
    {
        if (!preg_match(self::CODE_PATTERN, $attributeCode)) {
            throw new LocalizedException(__('"%1" is not an attribute code.', $attributeCode));
        }
        if ($this->isDenied($attributeCode)) {
            throw new LocalizedException(__('Workflows can\'t change the attribute "%1".', $attributeCode));
        }
        try {
            $attribute = $this->attributeRepository->get($this->entityType, $attributeCode);
        } catch (NoSuchEntityException $e) {
            throw new NoSuchEntityException(__('The attribute "%1" does not exist.', $attributeCode), $e);
        }
        if (!$attribute instanceof Attribute || !$this->isWritable($attribute)) {
            throw new LocalizedException(__('Workflows can\'t change the attribute "%1".', $attributeCode));
        }
        return $attribute;
    }

    public function isDenied(string $attributeCode): bool
    {
        return in_array(strtolower($attributeCode), array_map('strtolower', $this->deniedAttributes), true);
    }

    public function isWritable(AbstractAttribute $attribute): bool
    {
        return !$this->isDenied((string)$attribute->getAttributeCode())
            && $attribute->getData('is_visible')
            && $attribute->getBackendType() !== 'static'
            && !in_array($attribute->getFrontendInput(), self::COMPLEX_INPUTS, true);
    }
}
