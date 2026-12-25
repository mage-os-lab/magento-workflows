<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Test\Unit\View;

use PHPUnit\Framework\TestCase;

/**
 * Magento prints the title and content of a dialog as HTML, and the name of a
 * tag or field can come from anywhere, even from a customer
 */
class DialogTextTest extends TestCase
{
    public function testNamesInDialogsAreEscaped(): void
    {
        $scripts = dirname(__DIR__, 3) . '/view/adminhtml/web/js';
        $found = 0;
        foreach ([...glob("$scripts/*.js") ?: [], ...glob("$scripts/grid/*.js") ?: []] as $file) {
            preg_match_all('/\b(?:title|content): .*(?:%1|title\)|text\)).*/', (string) file_get_contents($file), $lines);
            foreach (preg_grep('/aria-/', $lines[0], PREG_GREP_INVERT) ?: [] as $line) {
                $found++;
                $this->assertStringContainsString('_.escape(', $line, basename($file));
            }
        }
        $this->assertSame(2, $found);
    }
}
