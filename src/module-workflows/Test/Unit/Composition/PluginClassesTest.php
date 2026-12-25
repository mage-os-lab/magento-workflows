<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Composition;

use PHPUnit\Framework\TestCase;

/**
 * Magento 2.4.5 can't compile a shop that has a virtual type as a plugin
 */
class PluginClassesTest extends TestCase
{
    public function testNoPluginIsAVirtualType(): void
    {
        $packages = dirname(__DIR__, 4);
        $plugins = $virtualTypes = [];
        foreach ([...glob("$packages/*/etc/di.xml") ?: [], ...glob("$packages/*/etc/*/di.xml") ?: []] as $file) {
            $config = simplexml_load_file($file);
            $plugins = [...$plugins, ...array_map('strval', $config->xpath('type/plugin/@type') ?: [])];
            $virtualTypes = [...$virtualTypes, ...array_map('strval', $config->xpath('virtualType/@name') ?: [])];
        }
        $this->assertTrue($plugins !== []);
        $this->assertSame([], array_values(array_intersect($plugins, $virtualTypes)));
    }
}
