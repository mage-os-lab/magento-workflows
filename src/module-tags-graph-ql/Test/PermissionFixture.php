<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\TagsGraphQl\Test;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\AuthorizationInterface;
use MageOS\Tags\Model\RecordPermission;
use MageOS\TagsGraphQl\Model\Access;

/**
 * An API actor with exactly the listed permissions and no implicit inheritance.
 */
class PermissionFixture
{
    /**
     * @param string[] $resources
     */
    public static function grant(int $kind, ?int $id, array $resources): Access
    {
        $actor = new class ($kind, $id) implements UserContextInterface {
            public function __construct(private readonly int $kind, private readonly ?int $id)
            {
            }

            public function getUserId(): ?int
            {
                return $this->id;
            }

            public function getUserType(): int
            {
                return $this->kind;
            }
        };
        $authorization = new class ($resources) implements AuthorizationInterface {
            /** @param string[] $resources */
            public function __construct(private readonly array $resources)
            {
            }

            public function isAllowed($resource, $privilege = null): bool
            {
                return in_array($resource, $this->resources, true);
            }
        };

        return new Access($actor, $authorization, new RecordPermission($authorization));
    }
}
