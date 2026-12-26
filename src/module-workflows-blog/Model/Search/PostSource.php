<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsBlog\Model\Search;

use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;
use MageOS\WorkflowsBlog\Model\PostData;
use MageOS\WorkflowsBlog\Model\PostOptions;

class PostSource extends RecordSource
{
    public function __construct(
        private readonly PostOptions $options,
        private readonly PostData $postData
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Blog Posts');
    }

    public function getDescription(): string
    {
        return (string) __('Finds blog posts, for example the newest ones.');
    }

    public function getRecordType(): string
    {
        return PostData::ENTITY_TYPE;
    }

    public function getTable(): string
    {
        return 'mageos_blog_post';
    }

    public function getIdColumn(): string
    {
        return 'post_id';
    }

    public function getAclResource(): string
    {
        return 'MageOS_Blog::post';
    }

    public function getScopeFields(): array
    {
        return ['store' => 'store_id', 'all' => true];
    }

    public function getFields(): array
    {
        return [
            'title' => Field::text((string) __('Title'), 'main.title'),
            'url' => Field::text((string) __('Link to the Post'), '')->addedLater()->onlyResult(),
            'url_key' => Field::text((string) __('URL Key'), 'main.url_key'),
            'short_content' => Field::text((string) __('Summary'), 'main.short_content'),
            'content' => Field::text((string) __('Text of the Post'), 'main.content')->onlySearch(),
            'status' => Field::select(
                (string) __('Status'),
                "ELT(main.status + 1, '" . implode("', '", PostData::STATUSES) . "')",
                $this->options->getStatuses(...)
            ),
            'publish_date' => Field::date((string) __('Publishing Date'), 'main.publish_date'),
            'author' => Field::text((string) __('Author'), 'author.name'),
            'category_id' => $this->link((string) __('Category'), 'category', $this->options->getCategories(...)),
            'tag_id' => $this->link((string) __('Tag'), 'tag', $this->options->getTags(...)),
            'views_count' => Field::number((string) __('Views'), 'main.views_count'),
            'created_at' => Field::date((string) __('Created'), 'main.creation_time'),
            'updated_at' => Field::date((string) __('Last Change'), 'main.update_time'),
            'store_id' => $this->link((string) __('Store View'), 'store', $this->options->getStoreViews(...)),
        ];
    }

    public function getJoins(): array
    {
        return ['author' => ['mageos_blog_author', 'author.author_id = main.author_id']];
    }

    public function complete(array $records): array
    {
        $storeIds = $this->postData->getStoreIds(array_keys($records));
        foreach ($records as $postId => $record) {
            $records[$postId]['url'] = $this->postData->getUrl((string) $record['url_key'], $storeIds[$postId] ?? 0);
        }
        return $records;
    }

    private function link(string $label, string $kind, \Closure $options): Field
    {
        return Field::related(
            $label,
            'main.post_id',
            'mageos_blog_post_' . $kind,
            'post_id',
            $kind . '_id',
            $options
        );
    }
}
