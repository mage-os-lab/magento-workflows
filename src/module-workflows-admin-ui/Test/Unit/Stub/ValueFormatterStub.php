<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Stub;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Option\OptionSourcePool;
use MageOS\Workflows\Model\Text\ListLayout;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\Workflows\Model\Variable\ReadableValue;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubStores;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use MageOS\WorkflowsAdminUi\Model\Execution\ValueFormatter;

/**
 * Formats values like an American shop
 */
class ValueFormatterStub extends ValueFormatter
{
    public function __construct(OptionSourcePool $optionSourcePool = new OptionSourcePool())
    {
        parent::__construct(
            $optionSourcePool,
            new ListLayout(),
            new ReadableValue(new ActionPool()),
            new ShopFormats(new StubTimezone(), new StubScopeConfig(), new StubStores())
        );
    }
}
