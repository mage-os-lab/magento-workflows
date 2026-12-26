<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Model\Execution;

use MageOS\Workflows\Test\Unit\Stub\StubRecordAccess;
use MageOS\Workflows\Api\EntityLookupInterface;
use MageOS\Workflows\Api\EntityTypeMetadataProviderInterface;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Lookup\RecordUrls;
use MageOS\Workflows\Model\Webapi\EntityTypeMetadata;
use MageOS\Workflows\Test\Unit\Stub\RecordingResourceConnection;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\WorkflowsAdminUi\Model\Execution\RecordLinks;
use MageOS\WorkflowsAdminUi\Model\Source\EntityType;
use PHPUnit\Framework\TestCase;

class RecordLinksTest extends TestCase
{
    /**
     * @param array<int, array<string, mixed>> $runs
     * @param array<int, string> $contexts
     * @return array<int, array{label: string, url: string}>
     */
    private function links(array $runs, array $contexts = [], bool $allowed = true): array
    {
        $orders = new class () implements EntityLookupInterface {
            public function search(string $query, int $limit): array
            {
                return [];
            }

            public function findIds(string $query, int $limit): array
            {
                return [];
            }

            public function getLabels(array $ids): array
            {
                return array_intersect_key([9 => '#000000009, Jane'], array_flip($ids));
            }
        };
        $types = new class () implements EntityTypeMetadataProviderInterface {
            public function getEntityTypes(): array
            {
                return [new EntityTypeMetadata('sales_order', 'Order')];
            }
        };
        $resource = new RecordingResourceConnection();
        $resource->answers = [$contexts];

        return (new RecordLinks(
            new EntityLookupPool(new StubRecordAccess($allowed), ['sales_order' => $orders]),
            new EntityType($types),
            new RecordUrls(new StubBackendUrl(), ['company' => 'b2b/company/edit/entity_id']),
            $resource
        ))->get($runs);
    }

    public function testARunWithoutARecordIsAboutNothing(): void
    {
        $links = $this->links([['execution_id' => 1, 'entity_type' => 'none', 'entity_id' => '111']]);

        $this->assertSame(['label' => '', 'url' => ''], $links[1]);
    }

    public function testNamesAndLinksTheRecord(): void
    {
        $links = $this->links([
            ['execution_id' => 1, 'entity_type' => 'sales_order', 'entity_id' => '9'],
            ['execution_id' => 2, 'entity_type' => 'sales_order', 'entity_id' => '10'],
            ['execution_id' => 3, 'entity_type' => 'quote', 'entity_id' => '4'],
        ]);

        $this->assertSame(
            ['label' => 'Order #000000009, Jane', 'url' => 'https://shop.test/admin/sales/order/view/order_id/9'],
            $links[1]
        );
        $this->assertSame(['label' => 'Order 10 (deleted)', 'url' => ''], $links[2]);
        $this->assertSame('', $links[3]['url']);
    }

    public function testARecordWithoutALookupIsNotCalledDeleted(): void
    {
        $links = $this->links([['execution_id' => 1, 'entity_type' => 'salesrule', 'entity_id' => '4']]);

        $this->assertSame(
            ['label' => 'salesrule 4', 'url' => 'https://shop.test/admin/sales_rule/promo_quote/edit/id/4'],
            $links[1]
        );
    }

    public function testOtherPackagesRegisterTheirPage(): void
    {
        $links = $this->links([['execution_id' => 1, 'entity_type' => 'company', 'entity_id' => '4']]);

        $this->assertSame(
            ['label' => 'company 4', 'url' => 'https://shop.test/admin/b2b/company/edit/entity_id/4'],
            $links[1]
        );
    }

    public function testShowsNoNamesAndNoLinkToSomebodyWhoMayNotOpenTheRecords(): void
    {
        $links = $this->links([['execution_id' => 1, 'entity_type' => 'sales_order', 'entity_id' => 9]], [], false);

        $this->assertSame(['label' => 'Order 9', 'url' => ''], $links[1]);
    }

    public function testARunWithoutARecordHasNoLabel(): void
    {
        $links = $this->links(
            [['execution_id' => 1, 'entity_type' => 'none', 'entity_id' => 0]],
            [1 => '{"trigger":{}}']
        );

        $this->assertSame(['label' => '', 'url' => ''], $links[1]);
    }

    public function testCountsCollectedRecords(): void
    {
        $links = $this->links(
            [
                ['execution_id' => 1, 'entity_type' => 'sales_order', 'entity_id' => 0],
                ['execution_id' => 2, 'entity_type' => null, 'entity_id' => 0],
            ],
            [1 => '{"trigger":{"batch":true,"count":12}}', 2 => '{"trigger":{}}']
        );

        $this->assertSame('Order, 12 collected', $links[1]['label']);
        $this->assertSame('', $links[2]['label']);
    }
}
