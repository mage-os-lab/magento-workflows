<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsBlog\Plugin;

use Magento\Framework\Model\AbstractModel;
use MageOS\Blog\Api\Data\PostInterface;
use MageOS\Blog\Api\PostRepositoryInterface;
use MageOS\WorkflowsBlog\Model\PostData;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Notices posts that go online: saved as published in the admin or over the
 * API, or published by the cron job on the planned date.
 */
class PostPublishedPlugin
{
    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly PostData $postData
    ) {
    }

    public function aroundSave(
        PostRepositoryInterface $subject,
        callable $proceed,
        PostInterface $post
    ): PostInterface {
        $wasPublished = $post->getPostId() !== null
            && $post instanceof AbstractModel
            && $this->isPublished((int) ($post->getOrigData('status') ?? $post->getStatus()));
        $saved = $proceed($post);

        if (!$wasPublished && $this->isPublished($saved->getStatus())) {
            $postId = (int) $saved->getPostId();
            $this->eventPublisher->publishSafely('blog.post_published', fn (): array => [
                'entity_id' => $postId,
                'store_id' => $this->postData->getWorkflowStoreId($postId),
            ]);
        }
        return $saved;
    }

    private function isPublished(int $status): bool
    {
        return (PostData::STATUSES[$status] ?? '') === 'published';
    }
}
