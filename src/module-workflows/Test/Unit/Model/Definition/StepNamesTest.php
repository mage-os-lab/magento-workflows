<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Definition;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;

class StepNamesTest extends TestCase
{
    /**
     * The editor has the same rule and the same cases, see app/test/describe.test.ts of the canvas
     */
    public function testAnActionIsCalledWhatItDoes(): void
    {
        $file = json_decode((string) file_get_contents(__DIR__ . '/_files/step_names.json'), true);
        foreach ($file['cases'] as $case => ['settings' => $settings, 'title' => $title]) {
            $this->assertSame(
                $title ?? 'Change It',
                StepNames::getNameOfAction('Change It', $file['form'], $settings),
                $case
            );
        }
    }

    public function testAWaitSaysHowLong(): void
    {
        $names = new StepNames(new ActionPool(), new StubTriggerRegistry());

        $this->assertSame(
            'Wait 1 day 12 hours',
            $names->getName(['type' => Definition::STEP_DELAY, 'config' => ['duration' => 'P1DT12H']])
        );
        $this->assertSame('Wait', $names->getName(['type' => Definition::STEP_DELAY, 'config' => []]));
        $this->assertSame('My pause', $names->getName(['type' => Definition::STEP_DELAY], ' My pause '));
    }

    public function testUsesTheWordsOfTheEditor(): void
    {
        $names = new StepNames(
            new ActionPool(),
            new StubTriggerRegistry(['sales.order.paid' => ['label' => 'Order Paid']])
        );

        $this->assertSame(
            'Wait for: Order Paid',
            $names->getName(['type' => Definition::STEP_WAIT, 'config' => ['event' => 'sales.order.paid']])
        );
        $this->assertSame('Wait until something happens', $names->getName(['type' => Definition::STEP_WAIT]));
        $this->assertSame('Repeat for each item', $names->getName(['type' => Definition::STEP_FOREACH]));
        $this->assertSame('Check a condition', $names->getName(['type' => Definition::STEP_BRANCH]));
    }
}
