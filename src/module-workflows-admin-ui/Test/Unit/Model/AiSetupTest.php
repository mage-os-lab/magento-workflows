<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Model;

use MageOS\Workflows\Api\EditorConfigProviderInterface;
use MageOS\Workflows\Model\Editor\EditorConfigPool;
use MageOS\WorkflowsAdminUi\Model\AiSetup;
use PHPUnit\Framework\TestCase;

class AiSetupTest extends TestCase
{
    public function testKnowsWhatThePackageForAiTellsTheEditor(): void
    {
        $this->assertSame([false, false, ''], $this->ask([]));
        $this->assertSame([true, false, ''], $this->ask(['endpoints' => ['aiDraft' => '/draft']]));
        $this->assertSame([false, true, ''], $this->ask(['notices' => ['ai' => 'No key yet']]));
        $this->assertSame(
            [false, true, '/settings'],
            $this->ask(['notices' => ['ai' => 'No key yet'], 'endpoints' => ['aiSetup' => '/settings']])
        );
    }

    /**
     * @param array<string, mixed> $config
     * @return array{bool, bool, string}
     */
    private function ask(array $config): array
    {
        $setup = new AiSetup(new EditorConfigPool([new class ($config) implements EditorConfigProviderInterface {
            public function __construct(private readonly array $config)
            {
            }

            public function getConfig(): array
            {
                return $this->config;
            }
        }]));

        return [$setup->isReady(), $setup->isMissing(), $setup->getUrl()];
    }
}
