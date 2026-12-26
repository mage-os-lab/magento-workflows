<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Test\Unit\Stub;

use Magento\Framework\Api\SearchCriteriaInterface;
use MageOS\RMA\Api\CommentRepositoryInterface;
use MageOS\RMA\Api\Data\CommentInterface;
use MageOS\RMA\Api\Data\CommentSearchResultsInterface;
use MageOS\RMA\Model\Comment;

class FakeCommentRepository implements CommentRepositoryInterface
{
    /** @var array<int, array<string, mixed>> */
    public array $saved = [];

    public function save(CommentInterface $comment): CommentInterface
    {
        /** @var Comment $comment */
        $this->saved[] = $comment->getData();
        return $comment;
    }

    public function get(int $entityId): CommentInterface
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function delete(CommentInterface $comment): bool
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function deleteById(int $entityId): bool
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getList(SearchCriteriaInterface $searchCriteria): CommentSearchResultsInterface
    {
        throw new \BadMethodCallException(__METHOD__);
    }
}
