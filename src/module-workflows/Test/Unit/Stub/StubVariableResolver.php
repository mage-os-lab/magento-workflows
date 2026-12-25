<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Lookup\RecordUrls;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\Workflows\Model\Variable\ReadableValue;
use MageOS\Workflows\Model\Variable\SecretsProviderInterface;
use MageOS\Workflows\Model\Variable\VariableResolver;

/**
 * The real one, in an American shop without stored keys unless a test says otherwise
 */
class StubVariableResolver extends VariableResolver
{
    public function __construct(
        SecretsProviderInterface $secretsProvider = new SecretsProviderStub(),
        ?ShopFormats $shopFormats = null,
        ?ReadableValue $readableValue = null
    ) {
        parent::__construct(
            $secretsProvider,
            $shopFormats ?? new ShopFormats(new StubTimezone(), new StubScopeConfig(), new StubStores()),
            $readableValue ?? new ReadableValue(new ActionPool()),
            new RecordUrls(new StubBackendUrl())
        );
    }
}
