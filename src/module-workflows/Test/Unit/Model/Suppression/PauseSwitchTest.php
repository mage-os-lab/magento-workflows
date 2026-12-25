<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Suppression;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;
use MageOS\Workflows\Test\Unit\Stub\InMemoryFlags;
use MageOS\Workflows\Test\Unit\Stub\InMemoryWorkflows;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class PauseSwitchTest extends TestCase
{
    private InMemoryFlags $flags;

    private InMemoryWorkflows $store;

    public function setUp(): void
    {
        $this->flags = new InMemoryFlags();
        $this->store = new InMemoryWorkflows();
    }

    public function testNothingStartsWhileAllArePausedAndEverybodySeesByWhom(): void
    {
        $switch = $this->getSwitch();
        $suppression = new WorkflowSuppression($switch);
        $this->assertSame([false, null], [$suppression->isSuppressed(), $switch->getNotice()]);
        $this->assertSame(['paused' => false, 'by' => null, 'at' => null, 'until' => null], $switch->getState());

        $switch->setPaused(true);

        $this->assertTrue($suppression->isSuppressed());
        // Another process, such as a consumer
        $state = $this->getSwitch()->getState();
        $this->assertSame([true, 'anna'], [$state['paused'], $state['by']]);
        $this->assertSame(1, preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $state['at']));
        $this->assertStringContainsString('anna paused all workflows', (string) $switch->getConfig()['notices']['paused']);

        $this->store->author = 'ben';
        $switch->setPaused(true);
        $this->assertSame('anna', $switch->getState()['by'], 'It was paused already');
        $switch->setPaused(false);
        $this->assertSame([false, 'ben'], [$switch->getState()['paused'], $switch->getState()['by']]);
        $this->assertSame([], $switch->getConfig());
    }

    public function testAPauseCanEndByItself(): void
    {
        $switch = $this->getSwitch();
        $switch->setPaused(true, new \DateTimeImmutable('+1 day'));
        $this->assertTrue($switch->isPaused());
        $this->assertStringContainsString('They start again on ', (string) $switch->getNotice());

        $this->endPauseAt('-1 hour');
        $switch = $this->getSwitch();
        $this->assertFalse($switch->isPaused());
        $this->assertNull($switch->getNotice());
        $this->assertSame([false, null], [$switch->getState()['paused'], $switch->getState()['until']]);

        $switch->setPaused(true);
        $this->assertSame(2, count($switch->getPauses()), 'The one that ended by itself is kept');
    }

    public function testRemembersInWhichPauseSomethingHappened(): void
    {
        $switch = $this->getSwitch();
        $switch->setPaused(true, new \DateTimeImmutable('+1 day'));
        $this->endPauseAt('-1 hour', '-3 hours');
        $switch = $this->getSwitch();

        $this->assertSame('anna', $switch->findPauseAt(gmdate('Y-m-d H:i:s', time() - 7200))['by'] ?? null);
        $this->assertNull($switch->findPauseAt(gmdate('Y-m-d H:i:s', time() - 4 * 3600)));
        $this->assertNull($switch->findPauseAt(gmdate('Y-m-d H:i:s', time() - 1800)));

        $this->store->author = 'ben';
        $switch->setPaused(true);
        $this->assertSame('ben', $switch->findPauseAt(gmdate('Y-m-d H:i:s'))['by'] ?? null);
        $switch->setPaused(false);
        $this->assertSame(['ben', 'anna'], array_column($switch->getPauses(), 'by'));
        $this->assertSame([], array_keys(array_column($switch->getPauses(), 'to'), null, true));
    }

    private function endPauseAt(string $until, string $from = '-2 hours'): void
    {
        $iso = static fn (string $time): string => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($time));
        $state = $this->flags->getFlagData(PauseSwitch::FLAG);
        $this->flags->saveFlag(PauseSwitch::FLAG, ['at' => $iso($from), 'until' => $iso($until)] + $state);
    }

    public function testTheServerCanKeepThemPaused(): void
    {
        $switch = $this->getSwitch(['mageos_workflows/general/suppress_all' => '1']);
        $this->assertTrue($switch->isPaused());
        $this->assertStringContainsString('All workflows are paused. ', (string) $switch->getNotice());

        $this->expectException(LocalizedException::class);
        $switch->setPaused(false);
    }

    /**
     * @param array<string, string> $config
     */
    private function getSwitch(array $config = []): PauseSwitch
    {
        return new PauseSwitch(
            $this->flags,
            new StubScopeConfig($config),
            $this->store->author(),
            new StubTimezone(),
            new NullLogger()
        );
    }
}
