<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Secrets\SecretReferences;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationContextResolver;

/**
 * The real check, for somebody who may or may not use stored passwords and keys
 */
class StubSecretReferences extends SecretReferences
{
    /**
     * @param array<string, ActionInterface> $actions
     */
    public function __construct(
        bool $isAllowed = true,
        array $actions = [],
        string $mode = ValidationContext::MODE_ADMIN_CONTEXT
    ) {
        parent::__construct(
            $pool = new ActionPool($actions),
            new StepNames($pool, new StubTriggerRegistry()),
            new class ($mode) extends ValidationContextResolver {
                public function __construct(private readonly string $mode)
                {
                }

                public function resolve(): ValidationContext
                {
                    return new ValidationContext($this->mode);
                }
            },
            new StubAuthorization($isAllowed ? [] : ['MageOS_Workflows::secrets'])
        );
    }
}
