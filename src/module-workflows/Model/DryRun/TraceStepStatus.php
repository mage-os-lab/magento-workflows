<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\DryRun;

/**
 * What a test says about one step:
 *
 *  - WOULD_RUN: it would work
 *  - WOULD_FAIL: it would fail. The test goes on, to find all problems at once.
 *  - SKIPPED: the action would leave this record alone
 *  - PRODUCTION_STOPS_HERE: a real run never gets here, because it failed before
 */
enum TraceStepStatus: string
{
    case WOULD_RUN = 'would_run';
    case WOULD_FAIL = 'would_fail';
    case SKIPPED = 'skipped';
    case PRODUCTION_STOPS_HERE = 'production_stops_here';
}
