<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Block\Adminhtml;

use MageOS\Workflows\Model\Health\HealthCheck;
use MageOS\WorkflowsAdminUi\Block\Adminhtml\Health;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class HealthTest extends TestCase
{
    /**
     * @param array<int, array{0: string, 1: string, 2?: string}>|null $checks code, status and detail, null to fail
     * @return string[]
     */
    private function problems(?array $checks): array
    {
        $healthCheck = new class ($checks) extends HealthCheck {
            public function __construct(private readonly ?array $checks)
            {
            }

            public function runChecks(): array
            {
                return array_map(static fn (array $check): array => [
                    'code' => $check[0],
                    'status' => $check[1],
                    'message' => 'consumer mageos.workflow.execute, see docs/15-operations.md',
                    'detail' => $check[2] ?? '',
                ], $this->checks ?? throw new \RuntimeException('no database'));
            }
        };
        $block = (new \ReflectionClass(Health::class))->newInstanceWithoutConstructor();
        foreach (['healthCheck' => $healthCheck, 'logger' => new NullLogger()] as $name => $value) {
            (new \ReflectionProperty(Health::class, $name))->setValue($block, $value);
        }
        return $block->getProblems();
    }

    public function testSaysNothingWhenAllIsWell(): void
    {
        $this->assertSame([], $this->problems([
            [HealthCheck::CODE_CRON_ALIVE, HealthCheck::STATUS_OK],
            [HealthCheck::CODE_QUEUE_BACKEND, HealthCheck::STATUS_WARN],
        ]));
    }

    public function testNamesACauseOnce(): void
    {
        $problems = $this->problems([
            [HealthCheck::CODE_CRON_ALIVE, HealthCheck::STATUS_FAIL],
            [HealthCheck::CODE_SWEEPER_SCHEDULED, HealthCheck::STATUS_WARN],
            [HealthCheck::CODE_OVERDUE_RESUMES, HealthCheck::STATUS_FAIL, '3'],
        ]);

        $this->assertCount(1, $problems);
        $this->assertStringContainsString('cron', $problems[0]);
    }

    public function testEventsThatNobodyReads(): void
    {
        $problems = $this->problems([[HealthCheck::CODE_QUEUE_BACKEND, HealthCheck::STATUS_FAIL, '12']]);

        $this->assertStringContainsString('more than 15 minutes: 12.', $problems[0]);
        $this->assertStringNotContainsString('RabbitMQ', $problems[0]);
    }

    public function testExplainsWhenEventsGoToTheWrongQueue(): void
    {
        $problems = $this->problems([[HealthCheck::CODE_QUEUE_MISMATCH, HealthCheck::STATUS_FAIL]]);

        $this->assertStringContainsString('queue settings', $problems[0]);
        $this->assertStringNotContainsString('RabbitMQ', $problems[0]);
        $this->assertStringNotContainsString('consumer', $problems[0]);
    }

    public function testNeverShowsTheTechnicalMessage(): void
    {
        $codes = [
            HealthCheck::CODE_QUEUE_BACKEND,
            HealthCheck::CODE_QUEUE_MISMATCH,
            HealthCheck::CODE_QUEUE_UNREACHABLE,
            HealthCheck::CODE_SWEEPER_SCHEDULED,
            HealthCheck::CODE_STUCK_EXECUTIONS,
            HealthCheck::CODE_OVERDUE_RESUMES,
            HealthCheck::CODE_ASYNC_EVENTS_MODULE,
            HealthCheck::CODE_TRIGGERS,
            'a_new_check',
        ];
        $problems = $this->problems(array_map(
            static fn (string $code): array => [$code, HealthCheck::STATUS_FAIL, 'My workflow'],
            $codes
        ));

        $this->assertCount(count($codes), $problems);
        $this->assertStringNotContainsString('docs/', implode(' ', $problems));
        $this->assertStringContainsString('My workflow', implode(' ', $problems));
        $this->assertCount(1, $this->problems(null));
    }
}
