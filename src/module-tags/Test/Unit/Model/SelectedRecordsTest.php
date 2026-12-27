<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Test\Unit\Model;

use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Ui\Component\MassAction\Filter;
use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\SelectedRecords;
use PHPUnit\Framework\TestCase;

class SelectedRecordsTest extends TestCase
{
    public function testFindsTheSelectedRecords(): void
    {
        $this->assertSame([3, 5], $this->selected(['3', '5'])->getIds(RecordType::Order));
    }

    /**
     * Somebody else may have deleted them since the list was loaded. "These entries
     * already have the tag" would be wrong, and a merge would create an empty tag.
     */
    public function testSaysWhenTheyAreGone(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('What you selected no longer exists. Reload the page.');
        $this->selected([])->getIds(RecordType::Order);
    }

    /**
     * @param string[] $found
     */
    private function selected(array $found): SelectedRecords
    {
        $filter = new class ($found) extends Filter {
            /**
             * @param string[] $found
             */
            public function __construct(private readonly array $found)
            {
            }

            public function getCollection($collection)
            {
                return $this;
            }

            /**
             * @return string[]
             */
            public function getAllIds(): array
            {
                return $this->found;
            }
        };
        $orders = new class extends OrderCollectionFactory {
            public function __construct()
            {
            }

            public function create($customerId = null)
            {
                return null;
            }
        };
        return new SelectedRecords(
            (new \ReflectionClass(Http::class))->newInstanceWithoutConstructor(),
            $filter,
            $orders,
            (new \ReflectionClass(CustomerCollectionFactory::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(ProductCollectionFactory::class))->newInstanceWithoutConstructor()
        );
    }
}
