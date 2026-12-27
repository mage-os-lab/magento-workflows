<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Test\Unit\Model;

use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\WorkflowsAi\Model\EditorConfig;
use MageOS\WorkflowsAi\Test\Unit\Stub\ProviderStub;
use PHPUnit\Framework\TestCase;

class EditorConfigTest extends TestCase
{
    private const EDITOR = 'MageOS_Workflows::manage';

    public function testOffersToDescribeAWorkflow(): void
    {
        $this->assertSame(['aiDraft'], array_keys($this->configFor([self::EDITOR])['endpoints']));
        $this->assertSame([], $this->configFor([]));
    }

    public function testSaysWhatIsMissingAndLinksToItForWhoeverMayDoIt(): void
    {
        $hint = ['ai' => 'No AI provider is set up.'];

        $config = $this->configFor([self::EDITOR, 'MageOS_AiBase::configuration'], false);
        $this->assertSame($hint, $config['notices']);
        $this->assertSame(['aiSetup'], array_keys($config['endpoints']));
        $this->assertStringContainsString('/section/mageos_ai/from_workflows/1', $config['endpoints']['aiSetup']);
        $this->assertSame(['notices' => $hint], $this->configFor([self::EDITOR], false));
        $this->assertSame([], $this->configFor([], false));
    }

    /**
     * @param string[] $allowed
     * @return array<string, mixed>
     */
    private function configFor(array $allowed, bool $isAvailable = true): array
    {
        $provider = new ProviderStub();
        $provider->isAvailable = $isAvailable;
        $authorization = new class ($allowed) implements AuthorizationInterface {
            public function __construct(private readonly array $allowed)
            {
            }

            public function isAllowed($resource, $privilege = null)
            {
                return in_array($resource, $this->allowed, true);
            }
        };

        return (new EditorConfig($provider, $authorization, new StubBackendUrl()))->getConfig();
    }
}
