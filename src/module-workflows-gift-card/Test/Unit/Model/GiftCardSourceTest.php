<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Test\Unit\Model;

use MageOS\WorkflowsGiftCard\Model\GiftCardOptions;
use MageOS\WorkflowsGiftCard\Model\Search\GiftCardSource;
use PHPUnit\Framework\TestCase;

class GiftCardSourceTest extends TestCase
{
    public function testFindsCardsWithoutTheirCodes(): void
    {
        $options = (new \ReflectionClass(GiftCardOptions::class))->newInstanceWithoutConstructor();
        $source = new GiftCardSource($options);

        foreach ($source->getFields() as $name => $field) {
            $shown = str_replace('RIGHT(main.code, 4)', '', $field->column);
            $this->assertFalse(str_contains($shown, 'main.code'), $name);
        }
        $this->assertSame('MageOS_GiftCard::cards', $source->getAclResource());
        $this->assertSame(
            ['active', 'used_up', 'expired', 'disabled'],
            array_column($source->getFields()['status']->getOptions(), 'value')
        );
    }
}
