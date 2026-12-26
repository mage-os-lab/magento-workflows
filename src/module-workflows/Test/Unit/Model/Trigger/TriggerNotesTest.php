<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Trigger;

use MageOS\Workflows\Model\Trigger\Config\Converter;
use MageOS\Workflows\Model\Trigger\TriggerNotes;
use MageOS\Workflows\Test\Unit\PackageLocator;
use MageOS\Workflows\Test\Unit\Stub\StubAuthorization;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;

class TriggerNotesTest extends TestCase
{
    private const IMPORT = 'mageos_workflows/general/suppress_bulk_imports';

    public function testItSaysWhatASettingOfTheShopMeans(): void
    {
        $this->assertSame([
            'text' => "Products from an import don't start it.",
            'url' => 'https://shop.test/admin/adminhtml/system_config/edit/section/mageos_workflows',
            'label' => 'Change',
        ], $this->notes([self::IMPORT => '1'])->get('catalog.product.updated'));
        $this->assertNull($this->notes([self::IMPORT => '0'])->get('catalog.product.updated'));
        $this->assertNull($this->notes([])->get('sales.order.created'));
        $this->assertNull($this->notes([])->get('unknown'));
        // Each workflow has its own number there
        $this->assertNull($this->notes([])->get('quote.abandoned'));
    }

    public function testNobodyGetsALinkToAPageTheyCannotOpen(): void
    {
        $notes = $this->notes([self::IMPORT => '1'], ['MageOS_Workflows::manage']);

        $this->assertNull($notes->get('catalog.product.updated')['url']);
    }

    /**
     * @param array<string, string> $settings
     * @param string[] $denied
     */
    private function notes(array $settings, array $denied = []): TriggerNotes
    {
        $triggers = [];
        foreach (PackageLocator::packageRoots() as $root) {
            if (is_file($root . '/etc/workflow_triggers.xml')) {
                $document = new \DOMDocument();
                $document->load($root . '/etc/workflow_triggers.xml');
                $triggers += (new Converter())->convert($document)['triggers'];
            }
        }
        return new TriggerNotes(
            new StubTriggerRegistry($triggers),
            new StubScopeConfig($settings),
            new StubBackendUrl(),
            new StubAuthorization($denied)
        );
    }
}
