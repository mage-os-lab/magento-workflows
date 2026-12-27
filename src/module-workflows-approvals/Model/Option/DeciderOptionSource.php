<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model\Option;

use MageOS\Workflows\Model\Option\AbstractOptionSource;
use MageOS\WorkflowsApprovals\Model\PossibleDeciders;

/**
 * The people or roles an approval step can name. Whoever may only look gets the name of the
 * stored one, see OptionSourceProvider.
 */
class DeciderOptionSource extends AbstractOptionSource
{
    public const ROLES = 'approval_roles';
    public const PEOPLE = 'approval_people';

    /**
     * @param string $code ROLES or PEOPLE
     */
    public function __construct(
        private readonly PossibleDeciders $deciders,
        private readonly string $code
    ) {
    }

    public function getCode(): string
    {
        return $this->code;
    }

    protected function loadOptions(): array
    {
        $labels = $this->code === self::ROLES ? $this->deciders->getRoles() : $this->deciders->getPeople();

        return array_map(
            static fn (string $label, int|string $value): array => ['value' => (string) $value, 'label' => $label],
            $labels,
            array_keys($labels)
        );
    }
}
