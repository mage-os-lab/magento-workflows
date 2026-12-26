<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Stub;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\Category;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * Categories 1 to 99, called "Category 1" and so on.
 */
class CategoryRepositoryStub implements CategoryRepositoryInterface
{
    public function get($categoryId, $storeId = null)
    {
        if ($categoryId > 99) {
            throw new NoSuchEntityException(__('No such category'));
        }
        return new class((int)$categoryId) extends Category {
            public function __construct(private readonly int $categoryId)
            {
            }

            public function getId()
            {
                return $this->categoryId;
            }

            public function getName()
            {
                return 'Category ' . $this->categoryId;
            }

            public function getData($key = '', $index = null)
            {
                return $key === 'description' ? 'Old text' : null;
            }
        };
    }

    public function save($category)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function delete($category)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function deleteByIdentifier($categoryId)
    {
        throw new \BadMethodCallException(__METHOD__);
    }
}
