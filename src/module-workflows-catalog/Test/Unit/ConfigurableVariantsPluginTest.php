<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit;

use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable;
use MageOS\WorkflowsCatalog\Plugin\ConfigurableVariantsPlugin;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeProduct;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\RecordingEventPublisher;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\FakeConnection;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\FakeResourceConnection;
use PHPUnit\Framework\TestCase;

class ConfigurableVariantsPluginTest extends TestCase
{
    public function testEveryAddedAndRemovedVariantIsPublished(): void
    {
        $resource = new class extends Configurable {
            public array $variants = [11 => '11', 12 => '12'];

            public function __construct()
            {
            }

            public function getChildrenIds($parentId, $required = true)
            {
                return [0 => $this->variants];
            }
        };
        $publisher = new RecordingEventPublisher();
        $plugin = new ConfigurableVariantsPlugin($publisher, new FakeResourceConnection(new FakeConnection()));
        $save = static function ($product, array $ids) use ($resource): Configurable {
            $resource->variants = array_combine($ids, $ids);
            return $resource;
        };
        $product = new FakeProduct(10);

        $plugin->aroundSaveProducts($resource, $save, $product, ['12', '13', '14']);
        $plugin->aroundSaveProducts($resource, $save, $product, ['12', '13', '14']);

        $this->assertSame([
            ['catalog.product.variant_added', 10, 13],
            ['catalog.product.variant_added', 10, 14],
            ['catalog.product.variant_removed', 10, 11],
        ], array_map(
            static fn (array $event): array => [
                $event['event'],
                $event['data']['entity_id'],
                $event['data']['variant_id'],
            ],
            $publisher->published
        ));
    }
}
