<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Category;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use MageOS\Workflows\Model\Action\AdminScope;
use MageOS\WorkflowsCatalog\Model\Attribute\ValueRemover;

/**
 * Saves single attributes of a category. Only the changed value goes to
 * Magento, so a store view doesn't get its own copy of all the others.
 */
class CategoryWriter
{
    public function __construct(
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly CategoryFactory $categoryFactory,
        private readonly ValueRemover $valueRemover,
        private readonly AdminScope $adminScope
    ) {
    }

    /**
     * @param int $categoryId
     * @param array<string, mixed> $values attribute code => stored value
     * @param int $storeId
     * @throws \Exception
     */
    public function write(int $categoryId, array $values, int $storeId): void
    {
        $change = $this->categoryFactory->create();
        $change->setId($categoryId);
        foreach ($values as $code => $value) {
            $change->setData($code, $value);
        }
        $this->adminScope->run(fn (): CategoryInterface => $this->categoryRepository->save($change), $storeId);
    }

    /**
     * @param Category $category
     * @param Attribute $attribute
     * @param int $storeId
     * @return bool false when there was nothing to remove
     * @throws \Exception
     */
    public function clear(Category $category, Attribute $attribute, int $storeId): bool
    {
        if (!$this->valueRemover->remove($category, CategoryInterface::class, $attribute, $storeId)) {
            return false;
        }
        // Updates indexes and page cache
        $this->write((int)$category->getId(), [], $storeId);
        return true;
    }
}
