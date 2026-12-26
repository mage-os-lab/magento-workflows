<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Test\Unit\Stub;

use MageOS\WorkflowsAi\Model\Draft\ConditionCatalog;

class ConditionCatalogStub extends ConditionCatalog
{
    public function __construct()
    {
    }

    public function get(string $entity): ?array
    {
        $field = static fn (string $type, string $input, array $operators, array $options = []): array
            => ['type' => $type, 'label' => 'Field', 'input' => $input, 'operators' => $operators, 'options' => $options];

        return $entity === 'none' ? ['root' => \stdClass::class, 'fields' => [], 'groups' => []] : [
            'root' => \stdClass::class,
            'fields' => [
                'grand_total' => $field('Order\Attribute', 'numeric', ['==', '>', '<', '()']),
                'status' => $field('Order\Attribute', 'select', ['==', '!='], [
                    'pending' => 'Pending', 'processing' => 'Processing', 'holded' => 'On Hold',
                ]),
            ],
            'groups' => [
                'customer' => ['type' => 'Customer\Combine', 'label' => 'Customer', 'fields' => [
                    'email' => $field('Customer\Attribute', 'string', ['==', '{}', 'empty', '!empty']),
                ]],
            ],
        ];
    }
}
