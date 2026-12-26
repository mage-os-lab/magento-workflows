<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsBlog\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\System\Store;

/**
 * The choices for conditions
 */
class PostOptions
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Store $store
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getStatuses(): array
    {
        return [
            ['value' => 'draft', 'label' => (string) __('Draft')],
            ['value' => 'scheduled', 'label' => (string) __('Scheduled')],
            ['value' => 'published', 'label' => (string) __('Published')],
            ['value' => 'archived', 'label' => (string) __('Archived')],
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getCategories(): array
    {
        return $this->load('category');
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getTags(): array
    {
        return $this->load('tag');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getStoreViews(): array
    {
        return $this->store->getStoreValuesForForm(false, true);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function load(string $kind): array
    {
        $connection = $this->resourceConnection->getConnection();
        $titles = $connection->fetchPairs(
            $connection->select()
                ->from($this->resourceConnection->getTableName('mageos_blog_' . $kind), [$kind . '_id', 'title'])
                ->order('title')
        );
        $options = [];
        foreach ($titles as $id => $title) {
            $options[] = ['value' => (string) $id, 'label' => (string) $title];
        }
        return $options;
    }
}
