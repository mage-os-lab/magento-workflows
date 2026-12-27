<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Search;

/**
 * A "Get data" source that can return each record's own lines in one batch.
 * The default source remains unchanged for existing runs and counts.
 */
interface LineItemSourceInterface
{
    /** Return a separate source that includes the list in the lines field. */
    public function withLineItems(): RecordSource;

    /** @return array<string, string> column code => translated label */
    public function getLineItemFields(): array;
}
