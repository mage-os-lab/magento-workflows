<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Test\Unit\Action\Product;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Action\AdminScope;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;
use MageOS\Workflows\Test\Unit\Stub\StubStores;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeCatalogProduct;
use MageOS\WorkflowsInventory\Action\Product\SetStock;
use MageOS\WorkflowsInventory\Model\DefaultStock;
use MageOS\WorkflowsInventory\Model\SourceStock;
use MageOS\WorkflowsInventory\Model\StockChangeOrigin;
use PHPUnit\Framework\TestCase;

class SetStockTest extends TestCase
{
    private DefaultStock $default;
    private SourceStock $sources;
    private StockChangeOrigin $origin;
    private string $type = 'simple';

    public function setUp(): void
    {
        $this->default = new class extends DefaultStock {
            /** @var array<string, mixed> */
            public array $stock = ['qty' => 5.0, 'is_in_stock' => true];

            public function __construct()
            {
            }

            public function hasQuantity($product): bool
            {
                return $product->getTypeId() === 'simple';
            }

            public function get($product): array
            {
                return $this->stock;
            }

            public function isAvailable($product, float $qty): bool
            {
                return $qty > 0 || !$this->hasQuantity($product);
            }

            public function save($product, float $qty, bool $isInStock): void
            {
                $this->stock = ['qty' => $qty, 'is_in_stock' => $isInStock];
            }
        };
        $this->sources = new class extends SourceStock {
            /** @var array<string, array<string, mixed>> */
            public array $stock = ['berlin' => ['qty' => 2.0, 'is_in_stock' => true]];

            public function __construct()
            {
            }

            public function getSources(): array
            {
                return ['default' => 'Default', 'berlin' => 'Berlin', 'rome' => 'Rome'];
            }

            public function get(string $sku, string $sourceCode): ?array
            {
                return $this->stock[$sourceCode] ?? null;
            }

            public function save(string $sku, string $sourceCode, float $qty, bool $isInStock): void
            {
                $this->stock[$sourceCode] = ['qty' => $qty, 'is_in_stock' => $isInStock];
            }
        };
        $this->origin = new class extends StockChangeOrigin {
            /** @var int[] */
            public array $productIds = [];

            public function __construct()
            {
            }

            public function remember(int $productId): void
            {
                $this->productIds[] = $productId;
            }
        };
    }

    public function testTheStatusFollowsTheQuantityUnlessChosen(): void
    {
        $cases = [
            [['qty' => '0'], 0.0, false],
            [['qty' => '12.5', 'is_in_stock' => ''], 12.5, true],
            [['qty' => '3', 'is_in_stock' => '0'], 3.0, false],
            [['is_in_stock' => true], 3.0, true],
            [['is_in_stock' => false], 3.0, false],
        ];
        foreach ($cases as [$config, $qty, $status]) {
            $this->assertTrue($this->execute($config)->isSuccess());
            $this->assertSame(['qty' => $qty, 'is_in_stock' => $status], $this->default->stock);
        }
        $this->assertSame('skipped', $this->execute(['is_in_stock' => '0'])->getStatus());
    }

    public function testOutputTellsWhatChanged(): void
    {
        $this->assertSame(
            ['sku' => 'SKU-42', 'qty' => 8.0, 'previous_qty' => 5.0, 'is_in_stock' => true, 'source_code' => ''],
            $this->execute(['qty' => '8'])->getOutput()
        );
    }

    public function testMistakesChangeNothing(): void
    {
        $mistakes = [
            'Enter a quantity or choose' => ['is_in_stock' => ''],
            '"abc" is not a quantity' => ['qty' => 'abc'],
            '"-1" is not a quantity' => ['qty' => '-1'],
            'can\'t be higher than' => ['qty' => '1e999'],
            'can\'t be in stock' => ['qty' => '0', 'is_in_stock' => '1'],
            'no inventory source "mars"' => ['qty' => '1', 'source_code' => 'mars'],
            'not kept in the source "rome"' => ['is_in_stock' => '0', 'source_code' => 'rome'],
        ];
        foreach ($mistakes as $message => $config) {
            $result = $this->execute($config);
            $this->assertStringContainsString($message, (string)$result->getError());
            $this->assertFalse($result->isRetryable());
        }
        $this->assertSame(['qty' => 5.0, 'is_in_stock' => true], $this->default->stock);
    }

    public function testAnEmptyVariableIsNotAnEmptyField(): void
    {
        $this->assertSame(
            ['sku', 'qty', 'source_code'],
            array_keys($this->action()->getConfigFieldTypes(), SetStock::OPTIONAL, true)
        );
    }

    public function testAConfigurableProductHasOnlyAStatus(): void
    {
        $this->type = 'configurable';
        $this->default->stock = ['qty' => 0.0, 'is_in_stock' => false];

        $this->assertStringContainsString('no quantity of its own', (string)$this->execute(['qty' => '5'])->getError());
        $this->assertTrue($this->execute(['is_in_stock' => '1'])->isSuccess());
        $this->assertTrue($this->default->stock['is_in_stock']);
    }

    public function testOneSourceIsChangedOnItsOwn(): void
    {
        $this->execute(['is_in_stock' => '0', 'source_code' => 'berlin']);
        $this->execute(['qty' => '4', 'source_code' => 'rome']);

        $this->assertSame(
            ['berlin' => ['qty' => 2.0, 'is_in_stock' => false], 'rome' => ['qty' => 4.0, 'is_in_stock' => true]],
            $this->sources->stock
        );
        $this->assertSame(['qty' => 5.0, 'is_in_stock' => true], $this->default->stock);
    }

    public function testTheTestModeSavesNothing(): void
    {
        $result = $this->action()->simulate(CatalogFixture::ctx(), ['qty' => '0']);

        $this->assertSame('Set the stock of product SKU-42 from 5 to 0 (out of stock)', $result->getOutput()['would']);
        $this->assertSame(5.0, $this->default->stock['qty']);
        $this->assertSame([], $this->origin->productIds);
    }

    public function testAChangeIsRememberedAsMadeByAWorkflow(): void
    {
        $this->execute(['qty' => '5']);
        $this->assertSame([], $this->origin->productIds, 'Nothing changed');

        $this->execute(['qty' => '4']);
        $this->execute(['qty' => '4', 'source_code' => 'rome']);
        $this->assertSame([42, 42], $this->origin->productIds);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function execute(array $config): ActionResultInterface
    {
        return $this->action()->execute(CatalogFixture::ctx(), $config);
    }

    private function action(): SetStock
    {
        return new SetStock(
            (new CatalogFixture([new FakeCatalogProduct(type: $this->type)]))->productTarget(),
            $this->default,
            $this->sources,
            $this->origin,
            new AdminScope(new StubStores(), new EntityCacheCleaner())
        );
    }
}
