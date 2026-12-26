<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Block\Adminhtml\Execution;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionStepInterface;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsAdminUi\Block\Adminhtml\Execution\View;
use PHPUnit\Framework\TestCase;

/**
 * Execution detail used to print stored codes (`complete`, `event`, `1`) straight
 * out of the row. These helpers project them through the SAME option sources the
 * executions grid filters on, so the page and its grid can never disagree.
 *
 * Step statuses are a strict SUBSET of the execution status codes (the step
 * interface declares everything but `cancelled`), which is why one ExecutionStatus
 * source labels both timelines — pinned below so a future divergence fails here
 * rather than silently rendering a raw code.
 *
 * View extends Backend\Block\Template, whose real constructor is layout-heavy and
 * unavailable here, so the block is an anonymous subclass with a no-op constructor
 * and its promoted dependencies injected by reflection (the posture
 * InstallWidgetMappingTest documents).
 */
class ViewLabelsTest extends TestCase
{
    public function testStatusRendersItsLabel(): void
    {
        $execution = $this->execution();
        $execution->setStatus(WorkflowExecutionInterface::STATUS_COMPLETE);

        $this->assertSame('Done', $this->block($execution)->getStatusLabel());
    }

    public function testUnknownStatusRendersItsRawCode(): void
    {
        $execution = $this->execution();
        $execution->setStatus('quarantined');

        $this->assertSame('quarantined', $this->block($execution)->getStatusLabel());
    }

    /**
     * Every status a STEP can carry must resolve; the execution-only `cancelled`
     * is the one code the two sets do not share.
     */
    public function testEveryStepStatusResolvesThroughTheExecutionStatusSource(): void
    {
        $block = $this->block($this->execution());
        $reflection = new \ReflectionClass(WorkflowExecutionStepInterface::class);

        foreach ($reflection->getConstants() as $name => $code) {
            if (!str_starts_with($name, 'STATUS_')) {
                continue;
            }
            $this->assertTrue(
                $block->getStepStatusLabel((string) $code) !== (string) $code,
                sprintf('step status %s has no label in ExecutionStatus', $name)
            );
        }
    }

    public function testUnknownStepStatusRendersItsRawCode(): void
    {
        $this->assertSame('parked', $this->block($this->execution())->getStepStatusLabel('parked'));
    }

    private function execution(): WorkflowExecutionStub
    {
        return new WorkflowExecutionStub('uuid-1', 1, 1);
    }

    private function block(?WorkflowExecutionInterface $execution): View
    {
        $block = new class ($execution) extends View {
            public function __construct(private readonly ?WorkflowExecutionInterface $stub = null)
            {
            }

            public function getExecution(): ?WorkflowExecutionInterface
            {
                return $this->stub;
            }
        };
        $summary = ['level' => 'done', 'text' => ''];
        (new \ReflectionProperty(View::class, 'summary'))->setValue($block, $summary);

        return $block;
    }
}
