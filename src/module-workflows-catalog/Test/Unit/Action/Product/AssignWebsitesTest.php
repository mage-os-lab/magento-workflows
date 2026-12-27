<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Action\Product;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\WorkflowsCatalog\Action\Product\AssignWebsites;
use MageOS\WorkflowsCatalog\Model\Option\WebsiteOptionSource;
use MageOS\WorkflowsCatalog\Model\Product\WebsiteTargetCheck;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeCatalogProduct;
use PHPUnit\Framework\TestCase;

/**
 * SKU-42 is on website 1. Websites 1 (Main), 2 (Outlet) and 3 (B2B) exist.
 */
class AssignWebsitesTest extends TestCase
{
    private CatalogFixture $fixture;

    public function setUp(): void
    {
        $this->fixture = new CatalogFixture([new FakeCatalogProduct(values: ['website_ids' => ['1']])]);
    }

    public function testWebsitesAreAddedRemovedAndReplaced(): void
    {
        $added = $this->change(['website_ids' => '1, 2']);
        $this->change(['website_ids' => '1', 'mode' => 'remove']);
        $this->change(['website_ids' => '2,3', 'mode' => 'replace']);

        $this->assertSame([[[2], []], [[], [1]], [[2, 3], [1]]], $this->fixture->writer->websiteChanges);
        $this->assertSame([1, 2], $added->getOutput()['website_ids']);
    }

    public function testRunningTwiceChangesNothing(): void
    {
        $this->assertSame('skipped', $this->change(['website_ids' => '1'])->getStatus());
        $this->assertSame('skipped', $this->change(['website_ids' => '2', 'mode' => 'remove'])->getStatus());
        $this->assertSame([], $this->fixture->writer->websiteChanges);
    }

    public function testUnusableInputIsRefused(): void
    {
        foreach ([
            '"Websites" is empty' => [],
            'no website with the ID "9"' => ['website_ids' => '1,9', 'mode' => 'replace'],
            'no website with the ID "foo"' => ['website_ids' => 'foo'],
            'Use add, remove or replace' => ['website_ids' => '1', 'mode' => 'x'],
        ] as $message => $config) {
            $result = $this->change($config);
            $this->assertTrue($result->isFailure(), $message);
            $this->assertFalse($result->isRetryable());
            $this->assertStringContainsString($message, (string)$result->getError());
        }
        $this->assertSame([], $this->fixture->writer->websiteChanges);
    }

    public function testTheTestModeNamesTheWebsites(): void
    {
        $result = $this->action()->simulate(CatalogFixture::ctx(), ['website_ids' => '2,3', 'mode' => 'replace']);

        $this->assertSame('Put product SKU-42 only on Outlet, B2B', $result->getOutput()['would']);
        $this->assertSame([], $this->fixture->writer->websiteChanges);
    }

    public function testTheVariantIsIdentifiedByItsIdAndNeverFallsBackToTheParent(): void
    {
        $this->fixture = new CatalogFixture([
            new FakeCatalogProduct(id: 42, sku: 'parent', type: 'configurable'),
            new FakeCatalogProduct(id: 43, sku: 'new-sku', values: ['website_ids' => ['1']]),
            new FakeCatalogProduct(id: 44, sku: 'old-sku'),
        ]);
        $ctx = CatalogFixture::ctx();
        $settings = ['target' => 'variant', 'website_ids' => '2'];
        foreach ([null, '0', 42, 600, '43a', [43]] as $id) {
            $ctx->setTrigger(['variant_id' => $id, 'variant_sku' => 'old-sku']);
            self::assertTrue($this->action()->execute($ctx, $settings)->isFailure());
        }
        self::assertSame([], $this->fixture->writer->websiteChanges);
        $ctx->setTrigger(['variant_id' => '43', 'variant_sku' => 'old-sku']);
        $result = $this->action()->execute($ctx, $settings);
        self::assertSame('new-sku', $result->getOutput()['sku']);
        self::assertSame([1], $result->getOutput()['previous_website_ids']);
        self::assertSame([1, 2], $result->getOutput()['website_ids']);
    }

    public function testOnlyAVariantStartCanSupplyTheChangedVariant(): void
    {
        $check = new WebsiteTargetCheck();
        $definition = json_encode(['schema' => 5, 'entry' => 'publish', 'steps' => ['publish' => [
            'type' => 'action', 'action' => 'product.assign_websites',
            'config' => ['website_ids' => '2', 'target' => 'variant'], 'next' => null,
        ]]], JSON_THROW_ON_ERROR);
        foreach (['variant_added' => 0, 'variant_removed' => 0, 'created' => 1] as $suffix => $errors) {
            $subject = new ValidationSubject(
                $definition,
                triggerType: 'event',
                triggerRef: 'catalog.product.' . $suffix,
                entityType: 'catalog_product',
                enabled: true
            );
            self::assertCount($errors, $check->check($subject, new ValidationContext()));
        }
    }

    public function testAnUnrecognizedTargetOrBulkRemovalIsRefused(): void
    {
        self::assertTrue($this->change(['website_ids' => '2', 'target' => 'wrong'])->isFailure());
        foreach (['remove', 'replace'] as $mode) {
            self::assertTrue($this->change([
                'target' => 'with_variants', 'website_ids' => '1', 'mode' => $mode,
            ])->isFailure());
        }
        self::assertSame([], $this->fixture->writer->websiteChanges);
    }

    private function change(array $config): ActionResultInterface
    {
        return $this->action()->execute(CatalogFixture::ctx(), $config);
    }

    private function action(): AssignWebsites
    {
        $websites = new class extends WebsiteOptionSource {
            public function __construct()
            {
            }

            protected function loadOptions(): array
            {
                return [
                    ['value' => '1', 'label' => 'Main'],
                    ['value' => '2', 'label' => 'Outlet'],
                    ['value' => '3', 'label' => 'B2B'],
                ];
            }
        };
        return new AssignWebsites($this->fixture->productTarget(), $websites, $this->fixture->writer);
    }
}
