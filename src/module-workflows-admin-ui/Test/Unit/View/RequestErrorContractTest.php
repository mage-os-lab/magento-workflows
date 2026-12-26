<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\View;

use PHPUnit\Framework\TestCase;

/**
 * The admin adds "A technical problem with the server …" to every failed
 * request, unless the request has an "error" of its own. "global: false"
 * doesn't stop it.
 */
class RequestErrorContractTest extends TestCase
{
    public function testAFailedRequestShowsOneMessage(): void
    {
        $requests = 0;
        $scripts = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/view/adminhtml/web/js')
        );
        foreach ($scripts as $script) {
            if ($script->getExtension() !== 'js') {
                continue;
            }
            preg_match_all('/\$\.ajax\(\{.*?\n\s*\}\)/s', (string) file_get_contents($script->getPathname()), $found);
            foreach ($found[0] as $request) {
                $requests++;
                $this->assertStringContainsString('error: $.noop', $request, $script->getFilename());
            }
        }
        $this->assertTrue($requests > 0);
    }
}
