<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Unit\Model\Validation;

use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\WorkflowsApprovals\Model\PossibleDeciders;
use MageOS\WorkflowsApprovals\Model\Validation\AssigneeCheck;
use PHPUnit\Framework\TestCase;

class AssigneeCheckTest extends TestCase
{
    public function testAWorkflowThatIsOnNeedsSomebodyWhoCanDecide(): void
    {
        $this->assertSame([], $this->check([]));
        $this->assertSame([], $this->check(['assignee_role' => 'sales']));
        $this->assertSame([], $this->check(['assignee_user' => 'dora']));

        $this->assertStringContainsString(
            'assignee_role: Nobody with the role "Accounting" can decide',
            $this->check(['assignee_role' => 'Accounting'])[0]
        );
        $this->assertStringContainsString(
            'assignee_user: "emil" can\'t decide',
            $this->check(['assignee_user' => 'emil'])[0]
        );
    }

    public function testOneThatIsOffCanBeImportedBeforeTheRoleExists(): void
    {
        $this->assertSame([], $this->check(['assignee_role' => 'Accounting'], false));
    }

    /**
     * @param array<string, string> $config
     * @return string[]
     */
    private function check(array $config, bool $isEnabled = true): array
    {
        $deciders = new class () extends PossibleDeciders {
            public function __construct()
            {
            }

            public function getRoles(): array
            {
                return ['Sales'];
            }

            public function getPeople(): array
            {
                return ['dora' => 'Dora Test'];
            }
        };
        $definition = json_encode(['schema' => 5, 'entry' => 'ask', 'steps' => ['ask' => [
            'type' => 'approval',
            'config' => ['title' => 'OK?', 'timeout' => 'P1D'] + $config,
            'on_approved' => null,
            'on_rejected' => null,
            'on_timeout' => null,
        ]]]);

        return array_map(
            static fn (ValidationMessage $message): string => $message->getField() . ': ' . $message->getMessage(),
            (new AssigneeCheck($deciders))->check(
                new ValidationSubject((string) $definition, enabled: $isEnabled),
                new ValidationContext()
            )
        );
    }
}
