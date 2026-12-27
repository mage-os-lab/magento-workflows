<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Action\Category;

use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\WorkflowsCatalog\Action\Category\SetAttribute;
use MageOS\WorkflowsCatalog\Model\Category\CategoryWriter;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CategoryRepositoryStub;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeAttribute;
use PHPUnit\Framework\TestCase;

class SetAttributeTest extends TestCase
{
    private object $writer;

    public function setUp(): void
    {
        $this->writer = new class extends CategoryWriter {
            public array $writes = [];
            public bool $hasOwnValue = true;
            public ?\Exception $error = null;

            public function __construct()
            {
            }

            public function write(int $categoryId, array $values, int $storeId): void
            {
                if ($this->error !== null) {
                    throw $this->error;
                }
                $this->writes[] = [$categoryId, $values, $storeId];
            }

            public function clear($category, $attribute, int $storeId): bool
            {
                if ($this->hasOwnValue) {
                    $this->writes[] = [$category->getId(), 'clear ' . $attribute->getAttributeCode(), $storeId];
                }
                return $this->hasOwnValue;
            }
        };
    }

    public function testTheChosenCategoryIsChanged(): void
    {
        $result = $this->change(['category_id' => '5', 'attribute_code' => 'is_active', 'value' => 'no', 'store_id' => '2']);

        $this->assertSame([[5, ['is_active' => '0'], 2]], $this->writer->writes);
        $this->assertSame('No', $result->getOutput()['value']);
        $this->assertSame('Category 5', $result->getOutput()['name']);
    }

    public function testACategoryWorkflowChangesItsOwnCategory(): void
    {
        $this->action()->execute(
            CatalogFixture::ctx(7, entityType: 'catalog_category'),
            ['attribute_code' => 'description', 'value' => 'New text']
        );

        $this->assertSame([[7, ['description' => 'New text'], 0]], $this->writer->writes);
    }

    public function testClearingNeedsNoValueAndCanHaveNothingToDo(): void
    {
        $config = ['category_id' => '5', 'attribute_code' => 'description', 'mode' => 'clear'];
        $result = $this->change($config);
        $this->assertSame([[5, 'clear description', 0]], $this->writer->writes);
        $this->assertSame('Old text', $result->getOutput()['previous_value']);

        $this->writer->hasOwnValue = false;
        $this->assertSame('skipped', $this->change($config)->getStatus());
    }

    public function testUnusableInputIsRefused(): void
    {
        foreach ([
            '"Attribute" is empty' => ['category_id' => '5', 'value' => 'x'],
            '"New value" is empty' => ['category_id' => '5', 'attribute_code' => 'description'],
            'Choose a category' => ['attribute_code' => 'description', 'value' => 'x'],
            '"abc" is not the ID of a category' =>
                ['category_id' => 'abc', 'attribute_code' => 'description', 'value' => 'x'],
            'ID 500 does not exist' => ['category_id' => '500', 'attribute_code' => 'description', 'value' => 'x'],
            'has no option "maybe"' => ['category_id' => '5', 'attribute_code' => 'is_active', 'value' => 'maybe'],
            '"Name" can\'t be empty' => ['category_id' => '5', 'attribute_code' => 'name', 'mode' => 'clear'],
            'can\'t change the attribute "url_key"' =>
                ['category_id' => '5', 'attribute_code' => 'url_key', 'value' => 'x'],
            'can\'t change the attribute "custom_layout_update"' =>
                ['category_id' => '5', 'attribute_code' => 'custom_layout_update', 'value' => 'x'],
        ] as $message => $config) {
            $result = $this->change($config);
            $this->assertTrue($result->isFailure(), $message);
            $this->assertFalse($result->isRetryable());
            $this->assertStringContainsString($message, (string)$result->getError());
        }
        $this->assertSame([], $this->writer->writes);
    }

    public function testOnlyTemporaryErrorsAreTriedAgain(): void
    {
        $config = ['category_id' => '5', 'attribute_code' => 'description', 'value' => 'x'];
        foreach ([
            [new LocalizedException(__('Invalid URL key')), false],
            [new \RuntimeException('Lock wait timeout'), true],
        ] as [$cause, $isTemporary]) {
            $this->writer->error = new CouldNotSaveException(
                __('Could not save category: %1', $cause->getMessage()),
                $cause
            );
            $result = $this->change($config);
            $this->assertStringContainsString($cause->getMessage(), (string)$result->getError());
            $this->assertSame($isTemporary, $result->isRetryable());
        }
    }

    public function testTheTestModeWritesNothing(): void
    {
        $result = $this->action()->simulate(
            CatalogFixture::ctx(entityType: 'sales_order'),
            ['category_id' => '5', 'attribute_code' => 'description', 'value' => 'New']
        );

        $this->assertSame(
            'Set "Description" of category Category 5 to "New" for all store views',
            $result->getOutput()['would']
        );
        $this->assertSame([], $this->writer->writes);
    }

    private function change(array $config): ActionResultInterface
    {
        return $this->action()->execute(CatalogFixture::ctx(entityType: 'sales_order'), $config);
    }

    private function action(): SetAttribute
    {
        $fixture = new CatalogFixture([], [
            new FakeAttribute('description', 'textarea', 'text'),
            new FakeAttribute('is_active', 'select', 'int', [0 => 'No', 1 => 'Yes']),
            new FakeAttribute('name', flags: ['is_required' => true]),
            new FakeAttribute('url_key'),
            new FakeAttribute('custom_layout_update', 'textarea', 'text'),
        ]);
        return new SetAttribute(
            new CategoryRepositoryStub(),
            $fixture->writableAttributes('CategoryAttributes'),
            $fixture->valueParser(),
            $fixture->storeScope(),
            $this->writer,
            CatalogFixture::loopItems()
        );
    }
}
