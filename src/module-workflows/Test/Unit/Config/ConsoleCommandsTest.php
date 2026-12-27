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
 * bin/magento builds every command for every call, also for setup:install, when there are no tables yet
 */
class ConsoleCommandsTest extends TestCase
{
    public function testNoCommandNeedsTheDatabaseToBeBuilt(): void
    {
        $root = PackageLocator::packageRoots()['module-workflows'] ?? dirname(__DIR__, 3);
        $config = new \DOMDocument();
        $config->load($root . '/etc/di.xml');
        $xpath = new \DOMXPath($config);

        foreach (glob($root . '/Console/Command/*.php') ?: [] as $file) {
            $class = 'MageOS\Workflows\Console\Command\\' . basename($file, '.php');
            $source = (string) file_get_contents($file);
            preg_match_all('/^use (MageOS\\\\\S+\\\\(\w+));/m', $source, $imports);
            preg_match_all('/private readonly \??(\w+) \$(\w+)/', $source, $parameters, PREG_SET_ORDER);
            foreach ($parameters as [, $type, $name]) {
                if (!in_array($type, $imports[2], true) || $type === 'SecretKeyValidator') {
                    continue;
                }
                $argument = $xpath->query(sprintf(
                    '//type[@name="%s"]/arguments/argument[@name="%s"]',
                    $class,
                    $name
                ))->item(0);
                $this->assertTrue(str_ends_with((string) $argument?->textContent, '\Proxy'), "$class: $type");
            }
        }
    }
}
