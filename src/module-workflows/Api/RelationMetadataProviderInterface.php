<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * GET /V1/workflows/meta/relations: lists the RelationPool as metadata.
 * ACL `MageOS_Workflows::view` (read-only, like the other meta endpoints).
 *
 * @api
 */
interface RelationMetadataProviderInterface
{
    /**
     * @return \MageOS\Workflows\Api\Data\RelationMetadataInterface[]
     */
    public function getRelations(): array;
}
