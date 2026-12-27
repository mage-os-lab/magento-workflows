<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Editor;

use MageOS\Workflows\Api\EditorConfigProviderInterface;
use MageOS\Workflows\Model\Editor\EditorConfigPool;
use PHPUnit\Framework\TestCase;

class EditorConfigPoolTest extends TestCase
{
    public function testAPackageAddsButNeverReplaces(): void
    {
        $provider = new class implements EditorConfigProviderInterface {
            public function getConfig(): array
            {
                return ['endpoints' => ['aiDraft' => '/draft', 'save' => '/evil'], 'grants' => ['manage' => true]];
            }
        };
        $config = ['endpoints' => ['save' => '/save'], 'grants' => ['manage' => false], 'mode' => 'edit'];

        $this->assertSame(
            [
                'endpoints' => ['save' => '/save', 'aiDraft' => '/draft'],
                'grants' => ['manage' => false],
                'mode' => 'edit',
            ],
            (new EditorConfigPool([$provider]))->extend($config)
        );
        $this->assertSame($config, (new EditorConfigPool())->extend($config));
    }

    public function testTheSearchWordsOfSeveralPackagesComeTogether(): void
    {
        $provider = static fn (array $words): EditorConfigProviderInterface => new class ($words) implements
            EditorConfigProviderInterface {
            public function __construct(private readonly array $words)
            {
            }

            public function getConfig(): array
            {
                return ['searchWords' => $this->words];
            }
        };

        $config = (new EditorConfigPool([
            $provider(['triggers' => ['sales.order.created' => 'new order']]),
            $provider(['triggers' => ['acme.parcel.lost' => 'missing'], 'actions' => ['acme.find' => 'search']]),
        ]))->extend([]);

        $this->assertEquals([
            'triggers' => ['sales.order.created' => 'new order', 'acme.parcel.lost' => 'missing'],
            'actions' => ['acme.find' => 'search'],
        ], $config['searchWords']);
    }
}
