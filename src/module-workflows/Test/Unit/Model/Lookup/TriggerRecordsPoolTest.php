<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Lookup;

use MageOS\Workflows\Api\BatchStartCheckInterface;
use MageOS\Workflows\Api\ChecksStartInterface;
use MageOS\Workflows\Api\EntityLookupInterface;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Lookup\TriggerRecordsPool;
use MageOS\Workflows\Test\Unit\Stub\StubRecordAccess;
use PHPUnit\Framework\TestCase;

class TriggerRecordsPoolTest extends TestCase
{
    private const REVIEW = ['id' => 7, 'hint' => '2 stars, by Ben', 'payload' => ['rating' => 2.0]];
    private const PRODUCTS = [
        ['id' => 8, 'label' => 'Bag', 'hint' => null, 'payload' => null],
        ['id' => 7, 'label' => 'Shirt', 'hint' => null, 'payload' => null],
    ];

    public function testOffersWhatTheTriggerStartsWith(): void
    {
        $pool = $this->getPool([self::REVIEW, ['id' => 9, 'hint' => 'Product is deleted', 'payload' => null]]);

        $this->assertSame(
            [['id' => 7, 'label' => 'Shirt', 'hint' => '2 stars, by Ben', 'payload' => ['rating' => 2.0]]],
            $pool->search('catalog_product', 'review_submitted', '')
        );
    }

    public function testOtherTriggersOfferTheRecordsAlone(): void
    {
        $this->assertSame(
            self::PRODUCTS,
            $this->getPool([self::REVIEW])->search('catalog_product', 'product_created', '')
        );
    }

    public function testWithoutPermissionForReviewsOnlyProductsAreOffered(): void
    {
        $this->assertSame(
            self::PRODUCTS,
            $this->getPool([self::REVIEW], false)->search('catalog_product', 'review_submitted', '')
        );
    }

    public function testAnyRecordWillDoBeforeTheFirstReview(): void
    {
        $this->assertSame(
            self::PRODUCTS,
            $this->getPool([])->search('catalog_product', 'review_submitted', 'a')
        );
    }

    public function testEventDetailsBelongOnlyToTheExpectedRecordType(): void
    {
        $pool = $this->getPool([self::REVIEW]);

        $this->assertSame(self::PRODUCTS, $pool->search('other', 'review_submitted', ''));
        $this->assertSame([], $pool->search('unknown', 'review_submitted', ''));
    }

    public function testCheckingASingleRecordRequiresBothPermissions(): void
    {
        $this->assertSame('Review pending', $this->getPool([])->getObstacle('review_submitted', 7));
        $this->assertNull($this->getPool([], false)->getObstacle('review_submitted', 7));
        $this->assertNull($this->getPool([], true, false)->getObstacle('review_submitted', 7));
    }

    public function testBothSearchesBoundTheRequestedPageSizeBeforeCallingTheSource(): void
    {
        $pool = $this->getPool([self::REVIEW]);

        $this->assertSame([], $pool->search('catalog_product', 'review_submitted', '', 0));
        $this->assertSame([], $pool->search('catalog_product', '', '', -1));
        $this->assertSame(100, $pool->search('catalog_product', 'review_submitted', 'limit', 500)[0]['payload']['limit']);
        $this->assertSame(100, $pool->search('catalog_product', '', 'limit', 500)[0]['id']);
        $this->assertSame(3, $pool->search('catalog_product', '', 'limit', 3)[0]['id']);
    }

    public function testASearchWithoutResultStaysEmpty(): void
    {
        $this->assertSame(
            [],
            $this->getPool([self::REVIEW])->search('catalog_product', 'review_submitted', 'unknown')
        );
    }

    public function testReasonsAreCheckedOnlyForTheAuthorizedPageAndKeepItsOrder(): void
    {
        $source = new class implements BatchStartCheckInterface {
            /** @var int[][] */
            public array $pages = [];

            public function getRecordType(): string
            {
                return 'catalog_product';
            }

            public function search(string $query, int $limit): array
            {
                return $query === '' ? [['id' => 6, 'hint' => null, 'payload' => null]] : [];
            }

            public function getObstacle(int $entityId): ?string
            {
                throw new \LogicException('A page should be checked together.');
            }

            public function getObstacles(array $entityIds): array
            {
                $this->pages[] = $entityIds;
                return [7 => 'Second', 6 => 'Outside page', 8 => 'First'];
            }
        };
        $this->assertSame(
            self::PRODUCTS,
            $this->getPool([], false, true, $source)->search('catalog_product', 'review_submitted', 'missing')
        );
        $this->assertSame(
            [],
            $this->getPool([], true, false, $source)->search('catalog_product', 'review_submitted', 'missing')
        );
        $pool = $this->getPool([], true, true, $source);
        $this->assertSame(self::PRODUCTS, $pool->search('other', 'review_submitted', 'missing'));
        $result = $pool->search('catalog_product', 'review_submitted', 'missing');
        $this->assertSame([[8, 7]], $source->pages);
        $this->assertSame([8, 7], array_column($result, 'id'));
        $this->assertSame(['First', 'Second'], array_column($result, 'hint'));
        $this->assertSame([null, null], array_column($result, 'payload'));
    }

    public function testAThirdPartySourceCanStillCheckOneRecordAtATime(): void
    {
        $this->assertSame(
            [['id' => 7, 'label' => 'Shirt', 'hint' => 'Review pending', 'payload' => null]],
            $this->getPool([['id' => 8, 'hint' => null, 'payload' => null]])
                ->search('catalog_product', 'review_submitted', 'pending')
        );
    }

    /**
     * @param array<int, array{id: int, hint: string|null, payload: array<string, mixed>|null}> $reviews
     */
    private function getPool(
        array $reviews,
        bool $isAllowed = true,
        bool $canReadProducts = true,
        ?ChecksStartInterface $source = null
    ): TriggerRecordsPool {
        $products = new class implements EntityLookupInterface {
            /**
             * @inheritDoc
             */
            public function search(string $query, int $limit): array
            {
                if ($query === 'limit') {
                    return [['id' => $limit, 'label' => 'Bag']];
                }
                return [['id' => 8, 'label' => 'Bag'], ['id' => 7, 'label' => 'Shirt']];
            }

            /**
             * @inheritDoc
             */
            public function findIds(string $query, int $limit): array
            {
                return [];
            }

            /**
             * @inheritDoc
             */
            public function getLabels(array $ids): array
            {
                return [7 => 'Shirt'];
            }
        };
        $source ??= new class ($reviews) implements ChecksStartInterface {
            /**
             * @param array<int, array{id: int, hint: string|null, payload: array<string, mixed>|null}> $reviews
             */
            public function __construct(private readonly array $reviews)
            {
            }

            public function getRecordType(): string
            {
                return 'catalog_product';
            }

            public function getObstacle(int $entityId): ?string
            {
                return $entityId === 7 && !in_array(7, array_column($this->reviews, 'id'), true)
                    ? 'Review pending'
                    : null;
            }

            /**
             * @inheritDoc
             */
            public function search(string $query, int $limit): array
            {
                if ($query === 'limit') {
                    return [['id' => 7, 'hint' => null, 'payload' => ['limit' => $limit]]];
                }
                return $query === 'unknown' || $query === 'pending' ? [] : $this->reviews;
            }
        };

        $access = new StubRecordAccess($canReadProducts, $isAllowed ? [] : ['reviews']);
        return new TriggerRecordsPool(
            new EntityLookupPool($access, ['catalog_product' => $products, 'other' => $products]),
            $access,
            ['review_submitted' => $source],
            ['review_submitted' => 'reviews']
        );
    }
}
