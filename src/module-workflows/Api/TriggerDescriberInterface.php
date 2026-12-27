<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * Puts a trigger reference that isn't an event into words. Register one per
 * trigger type into MageOS\Workflows\Model\PlainLanguageRenderer via di.xml.
 *
 * @api
 */
interface TriggerDescriberInterface
{
    /**
     * Start of a sentence, e.g. "Every day at 09:00". Never throws.
     */
    public function describe(string $triggerRef): string;

    /**
     * When the workflow starts next, in the time zone it is planned in. Null when it never
     * starts again or nobody can tell. Never throws.
     *
     * @param int[] $websiteIds the websites the workflow is for, empty for all
     */
    public function getNextStart(string $triggerRef, array $websiteIds): ?\DateTimeImmutable;
}
