<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Editor;

use MageOS\Workflows\Model\Editor\AdminNumbers;
use MageOS\Workflows\Test\Unit\Stub\StubLocaleResolver;
use PHPUnit\Framework\TestCase;

class AdminNumbersTest extends TestCase
{
    public function testTellsHowAPersonWritesNumbers(): void
    {
        $german = new AdminNumbers(new StubLocaleResolver('de_DE'));
        $this->assertSame(
            ['numbers' => ['locale' => 'de-DE', 'decimal' => ',', 'group' => '.']],
            $german->getConfig()
        );
        $this->assertSame('49,90', $german->getExample());

        $english = new AdminNumbers(new StubLocaleResolver());
        $this->assertSame(
            ['numbers' => ['locale' => 'en-US', 'decimal' => '.', 'group' => ',']],
            $english->getConfig()
        );
        $this->assertSame('49.90', $english->getExample());
    }
}
