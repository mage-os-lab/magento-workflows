<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCatalog\Test\Integration\Action\Product;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Website;
use Magento\Store\Api\WebsiteRepositoryInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\DryRun\SimulationContextFactory;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use MageOS\WorkflowsCatalog\Action\Product\AssignWebsites;
use MageOS\WorkflowsCatalog\Model\Lookup\VariantRecords;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/ConfigurableProduct/_files/product_configurable.php
 * @magentoDataFixture Magento/Store/_files/website.php
 */
class AssignWebsitesTest extends TestCase
{
    public function testTheParentAndItsVariantsCanBeListedIndependently(): void
    {
        $om = Bootstrap::getObjectManager();
        $website = (int) $om->get(WebsiteRepositoryInterface::class)->get('test')->getId();
        $products = $om->get(ProductRepositoryInterface::class);
        $parent = (int) $products->get('configurable')->getId();
        $first = (int) $products->get('simple_10')->getId();
        $other = (int) $products->get('simple_20')->getId();
        $all = [$parent, $first, $other];
        $action = $om->get(AssignWebsites::class);
        $trigger = $om->get(VariableCatalog::class)->getSamplePayload(
            'event',
            'catalog.product.variant_added',
            Product::ENTITY,
            $parent
        );
        // An XML example ID must never select an unrelated product.
        self::assertEmpty($trigger['variant_id'] ?? null);
        $records = $om->get(VariantRecords::class);
        $found = $records->search('simple_10', 10);
        self::assertCount(1, $found);
        self::assertSame($parent, $found[0]['id']);
        self::assertSame('Variant simple_10', $found[0]['hint']);
        self::assertSame(['variant_id' => $first, 'variant_sku' => 'simple_10'], $found[0]['payload']);
        self::assertCount(1, $records->search('', 1));
        self::assertSame([], $records->search('missing-SKU', 10));
        $trigger = array_replace($trigger, $found[0]['payload']);
        $ctx = $om->get(SimulationContextFactory::class)->create(0, Product::ENTITY, $parent, 1, $trigger, 'List');
        $config = ['website_ids' => (string) $website];
        $variant = $config + ['target' => 'variant'];
        $family = $config + ['target' => 'with_variants'];
        $before = $this->websites($all);
        $preview = $action->simulate($ctx, $variant);
        self::assertStringContainsString('simple_10', $preview->getOutput()['would']);
        self::assertSame($before, $this->websites($all));

        // Unchanged behavior for saved workflows without a target.
        self::assertTrue($action->execute($ctx, $config)->isSuccess());
        self::assertSame([$parent => [1, $website], $first => [1], $other => [1]], $this->websites($all));
        self::assertTrue($action->execute($ctx, $variant)->isSuccess());
        self::assertSame([$parent => [1, $website], $first => [1, $website], $other => [1]], $this->websites($all));
        self::assertSame('skipped', $action->execute($ctx, $variant)->getStatus());

        $preview = $action->simulate($ctx, $family);
        self::assertSame(1, $preview->getOutput()['variants_added']);
        self::assertStringContainsString('one more variant', $preview->getOutput()['would']);
        self::assertSame([1], $this->websites([$other])[$other]);
        self::assertSame(1, $action->execute($ctx, $family)->getOutput()['variants_added']);
        self::assertSame(array_fill_keys($all, [1, $website]), $this->websites($all));
        self::assertSame('skipped', $action->execute($ctx, $family)->getStatus());

        $removed = $action->execute($ctx, $variant + ['mode' => 'remove']);
        self::assertSame([1, $website], $removed->getOutput()['previous_website_ids']);
        self::assertSame([1], $removed->getOutput()['website_ids']);
        self::assertSame([$parent => [1, $website], $first => [1], $other => [1, $website]], $this->websites($all));
        self::assertSame('skipped', $action->execute($ctx, $variant + ['mode' => 'remove'])->getStatus());
        self::assertTrue($action->execute($ctx, $config + ['mode' => 'remove'])->isSuccess());
        self::assertSame([$parent => [1], $first => [1], $other => [1, $website]], $this->websites($all));
        self::assertSame(1, $action->execute($ctx, $family)->getOutput()['variants_added']);
        self::assertSame(array_fill_keys($all, [1, $website]), $this->websites($all));
    }

    /**
     * @param int[] $ids
     * @return array<int, int[]>
     */
    private function websites(array $ids): array
    {
        $websites = Bootstrap::getObjectManager()->get(Website::class)->getWebsites($ids);
        $byProduct = [];
        foreach ($ids as $id) {
            $byProduct[$id] = array_map('intval', $websites[$id] ?? []);
            sort($byProduct[$id]);
        }
        return $byProduct;
    }
}
