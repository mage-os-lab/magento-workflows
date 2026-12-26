<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Action\Product;

use Magento\Catalog\Api\Data\ProductLinkInterface;
use Magento\Catalog\Api\Data\ProductLinkInterfaceFactory;
use Magento\Catalog\Api\ProductLinkManagementInterface;
use Magento\Catalog\Api\ProductLinkRepositoryInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\WorkflowsCatalog\Action\Product\SetProductLinks;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeCatalogProduct;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeProductLink;
use PHPUnit\Framework\TestCase;

/**
 * SKU-42 is linked to A (related) and X (cross-sell). A, B and X exist.
 */
class SetProductLinksTest extends TestCase
{
    private ProductLinkRepositoryInterface $links;
    private CatalogFixture $fixture;

    public function setUp(): void
    {
        $this->fixture = new CatalogFixture([
            new FakeCatalogProduct(),
            new FakeCatalogProduct(1, 'A'),
            new FakeCatalogProduct(2, 'B'),
            new FakeCatalogProduct(3, 'X'),
        ]);
        $this->links = new class implements ProductLinkRepositoryInterface {
            /** @var string[] */
            public array $log = [];

            public function save($entity)
            {
                $this->log[] = 'add ' . $entity->getLinkType() . ' ' . $entity->getLinkedProductSku();
                return true;
            }

            public function delete($entity)
            {
                $this->log[] = 'remove ' . $entity->getLinkType() . ' ' . $entity->getLinkedProductSku();
                return true;
            }

            public function deleteById($sku, $type, $linkedProductSku)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function getList($product)
            {
                throw new \BadMethodCallException(__METHOD__);
            }
        };
    }

    public function testAddingKeepsWhatIsLinked(): void
    {
        $result = $this->change(['link_type' => 'related', 'skus' => 'a, B']);

        $this->assertSame(['add related B'], $this->links->log);
        $this->assertSame(['A', 'B'], $result->getOutput()['linked_skus']);
    }

    public function testReplacingAlsoRemovesButOnlyThisKindOfLink(): void
    {
        $result = $this->change(['link_type' => 'related', 'skus' => ['B'], 'mode' => 'replace']);

        $this->assertSame(['remove related A', 'add related B'], $this->links->log);
        $this->assertSame(['B'], $result->getOutput()['linked_skus']);
    }

    public function testRemovingWorksForProductsThatNoLongerExist(): void
    {
        $this->change(['link_type' => 'related', 'skus' => 'a,GONE', 'mode' => 'remove']);

        $this->assertSame(['remove related A'], $this->links->log);
    }

    public function testUnknownSkusAndTheProductItselfAreLeftOutAndReported(): void
    {
        $result = $this->change(['link_type' => 'related', 'skus' => 'B,NOPE,sku-42']);

        $this->assertSame(['add related B'], $this->links->log);
        $this->assertSame(
            ['NOPE does not exist', 'sku-42 is the product itself'],
            $result->getOutput()['warnings']
        );
    }

    public function testReplacingWithUnknownSkusOnlyKeepsTheOldLinks(): void
    {
        $result = $this->change(['link_type' => 'related', 'skus' => 'NOPE', 'mode' => 'replace']);

        $this->assertTrue($result->isFailure());
        $this->assertSame([], $this->links->log);
    }

    public function testRunningTwiceChangesNothing(): void
    {
        $this->assertSame('skipped', $this->change(['link_type' => 'related', 'skus' => 'A'])->getStatus());
        $this->assertSame([], $this->links->log);
    }

    public function testUnusableInputIsRefused(): void
    {
        foreach ([
            '"Kind" is empty' => ['skus' => 'A'],
            '"SKUs" is empty' => ['link_type' => 'related', 'skus' => ' , '],
            'Use related, crosssell or upsell' => ['link_type' => 'friends', 'skus' => 'A'],
            'Use add, remove or replace' => ['link_type' => 'related', 'skus' => 'A', 'mode' => 'x'],
        ] as $message => $config) {
            $result = $this->change($config);
            $this->assertTrue($result->isFailure());
            $this->assertStringContainsString($message, (string)$result->getError());
        }
        $this->assertSame([], $this->links->log);
    }

    public function testTheTestModeChangesNothing(): void
    {
        $result = $this->action()->simulate(CatalogFixture::ctx(), ['link_type' => 'related', 'skus' => 'B']);

        $this->assertStringContainsString('A, B', $result->getOutput()['would']);
        $this->assertSame([], $this->links->log);
    }

    private function change(array $config): ActionResultInterface
    {
        return $this->action()->execute(CatalogFixture::ctx(), $config);
    }

    private function action(): SetProductLinks
    {
        return new SetProductLinks(
            $this->fixture->productTarget(),
            $this->fixture->productRepository(),
            new class implements ProductLinkManagementInterface {
                public function getLinkedItemsByType($sku, $type)
                {
                    return match ($type) {
                        'related' => [new FakeProductLink($sku, $type, 'A', 1)],
                        'crosssell' => [new FakeProductLink($sku, $type, 'X', 1)],
                        default => [],
                    };
                }

                public function setProductLinks($sku, array $items)
                {
                    throw new \BadMethodCallException('Saves the whole product');
                }
            },
            $this->links,
            new class extends ProductLinkInterfaceFactory {
                public function __construct()
                {
                }

                public function create(array $data = []): ProductLinkInterface
                {
                    return new FakeProductLink();
                }
            },
            $this->fixture->writer
        );
    }
}
