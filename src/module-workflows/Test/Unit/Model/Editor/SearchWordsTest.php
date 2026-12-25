<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Editor;

use MageOS\Workflows\Model\Editor\SearchWords;
use MageOS\Workflows\Test\Unit\PackageLocator;
use PHPUnit\Framework\TestCase;

class SearchWordsTest extends TestCase
{
    public function testWordsForAFieldFindTheValueAndTheCondition(): void
    {
        $words = new SearchWords(
            ['sales.order.created' => 'new order'],
            ['notify.email' => 'send mail'],
            ['total_due' => 'unpaid, open amount']
        );

        $this->assertSame(['searchWords' => [
            'triggers' => ['sales.order.created' => 'new order'],
            'actions' => ['notify.email' => 'send mail'],
            'values' => ['total_due' => 'unpaid, open amount'],
            'conditions' => ['total_due' => 'unpaid, open amount'],
        ]], $words->getConfig());
    }

    /**
     * A renamed trigger or action would lose its words without anybody noticing.
     */
    public function testEveryPackageOnlyDescribesItsOwnTriggersAndActions(): void
    {
        $described = 0;
        foreach (PackageLocator::globInPackages('etc/di.xml') as $file) {
            $package = basename(dirname($file, 2));
            $xml = simplexml_load_file($file);
            $words = $xml->xpath('type[@name="' . SearchWords::class . '"]/arguments/argument') ?: [];
            foreach ($words as $argument) {
                $known = match ((string) $argument['name']) {
                    'triggers' => $this->getTriggers(dirname($file)),
                    'actions' => $this->getActions($xml),
                    default => null,
                };
                foreach ($argument->item as $item) {
                    $code = (string) $item['name'];
                    $this->assertTrue(trim((string) $item) !== '', "$package: $code has no words.");
                    if ($known !== null) {
                        $this->assertTrue(in_array($code, $known, true), "$package doesn't have $code.");
                    }
                    $described++;
                }
            }
        }
        $this->assertTrue($described > 0);
    }

    /**
     * @return string[]
     */
    private function getTriggers(string $etc): array
    {
        $file = $etc . '/workflow_triggers.xml';
        $triggers = is_file($file) ? simplexml_load_file($file)->xpath('//trigger/@event') : [];
        return array_map('strval', $triggers ?: []);
    }

    /**
     * @return string[]
     */
    private function getActions(\SimpleXMLElement $di): array
    {
        return array_map('strval', $di->xpath('//item/@name') ?: []);
    }
}
