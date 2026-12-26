<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Option;

use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Option\OptionSourcePool;
use PHPUnit\Framework\TestCase;

/**
 * Every list of choices in the editor works with the real tables behind it.
 *
 * @magentoAppArea adminhtml
 */
class OptionSourcesTest extends TestCase
{
    public function testEverySourceGivesChoices(): void
    {
        $pool = Bootstrap::getObjectManager()->get(OptionSourcePool::class);
        $this->assertContains('category_attributes', $pool->getCodes());
        foreach ($pool->getCodes() as $code) {
            foreach ($pool->get($code)->fetch('a') as $option) {
                $this->assertArrayHasKey('value', $option, $code);
                $this->assertNotSame('', (string)$option['label'], $code);
            }
        }
        $this->assertNotEmpty($pool->get('category_attributes')->fetch('description'));
    }
}
