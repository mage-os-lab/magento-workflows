<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Model\Validation;

use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\WorkflowsSales\Model\Validation\OnHoldCheck;
use PHPUnit\Framework\TestCase;

class OnHoldCheckTest extends TestCase
{
    public function testWarnsAboutAPathThatLeavesTheOrderOnHold(): void
    {
        $steps = [
            'hold' => $this->action('order.hold', 'ask'),
            'ask' => ['type' => 'approval', 'config' => ['title' => 'Ok?', 'timeout' => 'P2D'],
                'on_approved' => 'release', 'on_rejected' => 'cancel', 'on_timeout' => null],
            'release' => $this->action('order.unhold'),
            'cancel' => $this->action('order.cancel', 'mail'),
            'mail' => $this->action('notify.email'),
        ];
        $this->assertSame([['ask', 'on_timeout']], $this->check($steps));

        $steps['ask']['on_timeout'] = 'remind';
        $steps['remind'] = $this->action('notify.email');
        $this->assertSame([['remind', 'next']], $this->check($steps));

        $steps['remind']['next'] = 'ask';
        $steps['ask']['on_timeout'] = 'cancel';
        $this->assertSame([], $this->check($steps));
    }

    public function testAWorkflowThatOnlyPutsOrdersOnHoldIsMeantLikeThat(): void
    {
        $this->assertSame([], $this->check([
            'hold' => $this->action('order.hold', 'mail'),
            'mail' => $this->action('notify.email'),
        ]));
        $this->assertSame([], $this->check(['release' => $this->action('order.unhold')]));
    }

    /**
     * @return array<string, mixed>
     */
    private function action(string $code, ?string $next = null): array
    {
        return ['type' => 'action', 'action' => $code, 'config' => [], 'next' => $next];
    }

    /**
     * @param array<string, array<string, mixed>> $steps
     * @return array<int, array{?string, ?string}> step and path
     */
    private function check(array $steps): array
    {
        $subject = new ValidationSubject(
            (string) json_encode(['schema' => 5, 'entry' => array_key_first($steps), 'steps' => $steps]),
            enabled: true
        );
        return array_map(function (ValidationMessage $message): array {
            $this->assertSame('warning', $message->getSeverity());

            return [$message->getStepKey(), $message->getEdge()];
        }, (new OnHoldCheck())->check($subject, new ValidationContext()));
    }
}
