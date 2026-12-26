<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsReview\Test\Unit\Stub;

use MageOS\WorkflowsScheduler\Test\Unit\Stub\FakeSelect;

/**
 * The votes of reviews, as FakeResourceConnection's connection
 */
class FakeReviewDb
{
    /** @var array<int, array{review_id:int, entity_pk_value:int, percent:float}> */
    private array $votes = [];

    public function addVote(int $reviewId, int $productId, float $percent): void
    {
        $this->votes[] = [
            'review_id' => $reviewId,
            'entity_pk_value' => $productId,
            'percent' => $percent,
        ];
    }

    /**
     * The stars of one review, a star is 20 percent
     */
    public function fetchCol($select, $bind = []): array
    {
        $votes = array_filter(
            $this->votes,
            static fn (array $vote): bool => $vote['review_id'] === (int) $select->whereValue('review_id')
        );
        return array_map(static fn (array $vote): string => (string) ($vote['percent'] / 20), array_values($votes));
    }

    public function select(): FakeSelect
    {
        return new FakeSelect();
    }
}
