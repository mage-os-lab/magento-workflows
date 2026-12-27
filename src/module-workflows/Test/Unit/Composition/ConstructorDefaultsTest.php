<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Composition;

use PHPUnit\Framework\TestCase;

/**
 * setup:di:compile writes the defaults of constructors into a file. An object
 * can't be read back from there, so every page of the shop would crash.
 */
class ConstructorDefaultsTest extends TestCase
{
    public function testNoConstructorHasAnObjectAsDefault(): void
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 4), \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $file): bool => !in_array($file->getFilename(), ['Test', 'app', 'node_modules'], true)
        ));
        foreach ($files as $file) {
            $code = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            $isFound = preg_match('/function __construct(\((?:[^()]|(?1))*\))/', $code, $match) === 1;
            if ($isFound && preg_match('/=\s*new\b/', $match[1]) === 1) {
                $found[] = $file->getFilename();
            }
        }
        $this->assertSame([], $found, 'Make these optional and create the object in the constructor.');
    }
}
