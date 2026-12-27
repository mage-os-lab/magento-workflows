<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Config;

use MageOS\Workflows\Test\Unit\PackageLocator;
use PHPUnit\Framework\TestCase;

/**
 * Command::SUCCESS came with Symfony 5, Magento 2.4.5 still ships Symfony 4.
 * Cli::RETURN_SUCCESS works everywhere.
 */
class ConsoleReturnCodeContractTest extends TestCase
{
    public function testCommandsUseMagentosReturnCodes(): void
    {
        $files = [];
        foreach (PackageLocator::packageRoots() as $root) {
            array_push($files, ...(glob($root . '/Console/Command/*.php') ?: []));
        }
        $this->assertTrue($files !== []);
        foreach ($files as $file) {
            $this->assertFalse(
                (bool) preg_match('/\bCommand::(SUCCESS|FAILURE|INVALID)\b/', (string) file_get_contents($file)),
                basename($file)
            );
        }
    }
}
