<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Variable;

use Magento\TestFramework\Helper\Bootstrap;
use Magento\Variable\Model\Variable;
use MageOS\WorkflowsActionsCore\Action\Variable\ClearCustomVariable;
use MageOS\WorkflowsActionsCore\Action\Variable\SetCustomVariable;
use MageOS\WorkflowsActionsCore\Test\Integration\Action\ActionTestCase;

/**
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class CustomVariableTest extends ActionTestCase
{
    public function testAVariableIsSetAndClearedPerStoreView(): void
    {
        Bootstrap::getObjectManager()->create(Variable::class)
            ->setStoreId(0)
            ->addData(['code' => 'wf_note', 'name' => 'Note', 'plain_value' => 'Old', 'html_value' => '<b>Old</b>'])
            ->save();
        $set = $this->resolve(SetCustomVariable::class);
        $clear = $this->resolve(ClearCustomVariable::class);
        $ctx = $this->buildContext(1);

        $this->assertTrue($set->execute($ctx, ['code' => 'wf_note', 'value' => 'New'])->isSuccess());
        $config = ['code' => 'wf_note', 'store_id' => '1'];
        $this->assertTrue($set->execute($ctx, $config + ['value' => 'Only <i>here</i>'])->isSuccess());
        $this->assertSame('New', $this->value(0));
        $this->assertSame('Only &lt;i&gt;here&lt;/i&gt;', $this->value(1));

        $this->assertTrue($clear->execute($ctx, $config)->isSuccess());
        $this->assertSame('New', $this->value(1));
        $this->assertTrue($clear->execute($ctx, ['code' => 'wf_note'])->isSuccess());
        $this->assertSame('', $this->value(0));
        $this->assertSame('skipped', $clear->execute($ctx, ['code' => 'wf_note'])->getStatus());

        // The variable is empty now, not broken
        $this->assertTrue($set->execute($ctx, $config + ['value' => 'Back'])->isSuccess());
        $this->assertSame('Back', $this->value(1));
    }

    private function value(int $storeId): string
    {
        return (string)Bootstrap::getObjectManager()->create(Variable::class)->setStoreId($storeId)->loadByCode('wf_note')->getValue();
    }
}
