<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Test\Unit\Model;

use Magento\Store\Model\System\Store;
use MageOS\Workflows\Test\Unit\Stub\RecordingResourceConnection;
use MageOS\WorkflowsRma\Model\ReturnOptions;
use MageOS\WorkflowsRma\Model\ReturnPayload;
use MageOS\WorkflowsRma\Model\Search\ReturnSource;
use PHPUnit\Framework\TestCase;

class ReturnSourceTest extends TestCase
{
    private RecordingResourceConnection $resource;
    private ReturnSource $source;

    public function setUp(): void
    {
        $this->resource = new RecordingResourceConnection();
        $store = new class () extends Store {
            public function __construct()
            {
            }
        };
        $this->source = new ReturnSource(
            new ReturnOptions($this->resource),
            $store,
            new ReturnPayload($this->resource)
        );
    }

    public function testSearchesByCodeAndReturnsTheName(): void
    {
        $this->resource->answers = [['approved' => 'Approved', 'my_own' => 'In the workshop']];
        $fields = $this->source->getFields();

        $this->assertSame(
            [['value' => 'approved', 'label' => 'Approved'], ['value' => 'my_own', 'label' => 'In the workshop']],
            $fields['status']->getOptions()
        );
        $this->assertFalse($fields['status']->isInResult);
        $this->assertFalse($fields['status_label']->isInSearch);
        $this->assertSame('MageOS_RMA::rma_manage', $this->source->getAclResource());
    }

    public function testAddsTheItemsOfEachReturn(): void
    {
        $this->resource->answers = [[
            ['rma_id' => '4', 'sku' => 'bag', 'qty_requested' => '1'],
            ['rma_id' => '4', 'sku' => 'belt', 'qty_requested' => '2'],
        ]];

        $records = $this->source->complete([4 => ['entity_id' => 4], 5 => ['entity_id' => 5]]);

        $this->assertSame(['bag', 'belt'], array_column($records[4]['items'], 'sku'));
        $this->assertSame([], $records[5]['items']);
        $this->assertSame([], $this->source->complete([]));
    }
}
