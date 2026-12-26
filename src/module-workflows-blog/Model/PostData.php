<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsBlog\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Blog\Model\Url\Permalink;

/**
 * Blog posts with their links and with names instead of numbers
 */
class PostData
{
    public const ENTITY_TYPE = 'blog_post';

    /** \MageOS\Blog\Model\BlogPostStatus */
    public const STATUSES = [0 => 'draft', 1 => 'scheduled', 2 => 'published', 3 => 'archived'];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly StoreManagerInterface $storeManager,
        private readonly Permalink $permalink
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPost(int $postId): ?array
    {
        $connection = $this->resourceConnection->getConnection();
        $post = $connection->fetchRow(
            $connection->select()
                ->from(['main' => $this->getTable('mageos_blog_post')], [
                    'entity_id' => 'post_id',
                    'title',
                    'url_key',
                    'short_content',
                    'content',
                    'status',
                    'publish_date',
                    'featured_image',
                    'reading_time',
                    'views_count',
                    'author_id',
                    'created_at' => 'creation_time',
                    'updated_at' => 'update_time',
                ])
                ->joinLeft(
                    ['author' => $this->getTable('mageos_blog_author')],
                    'author.author_id = main.author_id',
                    ['author' => 'name']
                )
                ->where('main.post_id = ?', $postId)
        );
        if (!$post) {
            return null;
        }
        $post['entity_id'] = $postId;
        $post['status'] = self::STATUSES[(int) $post['status']] ?? $post['status'];
        $post['categories'] = $this->getTitles('category', $postId);
        $post['tags'] = $this->getTitles('tag', $postId);
        $post['store_id'] = $this->getWorkflowStoreId($postId);
        $storeId = $this->getStoreIds([$postId])[$postId] ?? Store::DEFAULT_STORE_ID;
        $image = ltrim((string) $post['featured_image'], '/');
        $post['image_url'] = $image === ''
            ? null
            : $this->getStore($storeId)->getBaseUrl(UrlInterface::URL_TYPE_MEDIA) . 'mageos_blog/' . $image;
        $post['url'] = $this->getUrl((string) $post['url_key'], $storeId);
        unset($post['featured_image']);
        return $post;
    }

    /**
     * A store view each post is in, 0 for the ones in all of them
     *
     * @param int[] $postIds
     * @return array<int, int> post ID => store ID
     */
    public function getStoreIds(array $postIds): array
    {
        $connection = $this->resourceConnection->getConnection();

        return array_map('intval', $connection->fetchPairs(
            $connection->select()
                ->from($this->getTable('mageos_blog_post_store'), ['post_id', new \Zend_Db_Expr('MIN(store_id)')])
                ->where('post_id IN (?)', $postIds, \Zend_Db::INT_TYPE)
                ->group('post_id')
        ));
    }

    /**
     * The store view that decides which workflows run for a post: 0, so all of
     * them, if it is in several websites. One view would hide it from the
     * workflows of the other websites.
     */
    public function getWorkflowStoreId(int $postId): int
    {
        $connection = $this->resourceConnection->getConnection();
        $storeIds = array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->getTable('mageos_blog_post_store'), ['store_id'])
                ->where('post_id = ?', $postId)
                ->order('store_id')
        ));
        $websiteIds = array_unique(array_map(
            fn (int $storeId): int => (int) $this->storeManager->getStore($storeId)->getWebsiteId(),
            $storeIds
        ));
        return count($websiteIds) === 1 ? $storeIds[0] : Store::DEFAULT_STORE_ID;
    }

    public function getUrl(string $urlKey, int $storeId): string
    {
        $store = $this->getStore($storeId);

        return $store->getBaseUrl() . $this->permalink->getPostPath($urlKey, (int) $store->getId());
    }

    private function getStore(int $storeId): Store
    {
        $store = $storeId === Store::DEFAULT_STORE_ID
            ? $this->storeManager->getDefaultStoreView()
            : $this->storeManager->getStore($storeId);
        if (!$store instanceof Store) {
            throw new \RuntimeException('This shop has no default store view.');
        }
        return $store;
    }

    /**
     * Titles of the categories or tags of a post: "Guides, Coffee"
     */
    private function getTitles(string $kind, int $postId): string
    {
        $connection = $this->resourceConnection->getConnection();

        return implode(', ', $connection->fetchCol(
            $connection->select()
                ->from(['main' => $this->getTable('mageos_blog_' . $kind)], ['title'])
                ->join(
                    ['link' => $this->getTable('mageos_blog_post_' . $kind)],
                    sprintf('link.%1$s_id = main.%1$s_id', $kind),
                    []
                )
                ->where('link.post_id = ?', $postId)
                ->order('main.title')
        ));
    }

    private function getTable(string $name): string
    {
        return $this->resourceConnection->getTableName($name);
    }
}
