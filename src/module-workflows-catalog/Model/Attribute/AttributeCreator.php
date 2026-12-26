<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Attribute;

use Magento\Catalog\Api\Data\ProductAttributeInterfaceFactory;
use Magento\Catalog\Api\ProductAttributeManagementInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Model\Product\ReservedAttributeList;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Eav\Api\Data\AttributeOptionInterfaceFactory;
use Magento\Eav\Model\Entity\Attribute\Set as AttributeSet;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * Creates product attributes and puts them into attribute sets.
 */
class AttributeCreator
{
    public function __construct(
        private readonly ProductAttributeRepositoryInterface $attributeRepository,
        private readonly ProductAttributeInterfaceFactory $attributeFactory,
        private readonly AttributeOptionInterfaceFactory $optionFactory,
        private readonly ProductAttributeManagementInterface $attributeManagement,
        private readonly AttributeSet $attributeSet,
        private readonly ReservedAttributeList $reservedAttributes
    ) {
    }

    public function find(string $code): ?Attribute
    {
        try {
            /** @var Attribute $attribute */
            $attribute = $this->attributeRepository->get($code);
        } catch (NoSuchEntityException $e) {
            return null;
        }
        return $attribute;
    }

    /**
     * @param string $code
     * @param string $label
     * @param array<string, mixed> $settings values as in the attribute form (frontend_input, is_global, ...)
     * @param string[] $options names of the options of a drop-down
     * @throws LocalizedException
     */
    public function create(string $code, string $label, array $settings, array $options): void
    {
        /** @var Attribute $attribute */
        $attribute = $this->attributeFactory->create();
        $attribute->addData($settings + [
            'attribute_code' => $code,
            'is_required' => 0,
            'is_unique' => 0,
            'is_user_defined' => 1,
        ]);
        $attribute->setDefaultFrontendLabel($label);
        // @phpstan-ignore argument.type (the core docblock names another attribute class, core passes this one)
        if ($this->reservedAttributes->isReservedAttribute($attribute)) {
            throw new LocalizedException(__('Magento uses the code "%1" itself. Choose another one.', $code));
        }
        if ($options !== []) {
            $attribute->setOptions(array_map(
                fn (string $name) => $this->optionFactory->create()->setLabel($name),
                $options
            ));
        }
        $this->attributeRepository->save($attribute);
    }

    /**
     * @param string $code
     * @param int[] $attributeSetIds
     * @return int number of attribute sets that didn't have it
     * @throws LocalizedException
     */
    public function assign(string $code, array $attributeSetIds): int
    {
        $added = 0;
        foreach ($attributeSetIds as $attributeSetId) {
            /** @var Attribute $attribute */
            $attribute = clone $this->attributeRepository->get($code);
            $attribute->setAttributeSetId($attributeSetId)->setEntityAttributeId(null);
            if ($attribute->loadEntityAttributeIdBySet()->getEntityAttributeId()) {
                continue;
            }
            $groupId = (int)$this->attributeSet->getDefaultGroupId($attributeSetId);
            $this->attributeManagement->assign($attributeSetId, $groupId, $code, 999);
            $added++;
        }
        return $added;
    }
}
