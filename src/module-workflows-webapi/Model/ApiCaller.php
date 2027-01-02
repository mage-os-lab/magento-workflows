<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model;

use Magento\Framework\App\Area;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\State;
use Magento\Framework\Code\Generator\Autoloader;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\ObjectManagerInterface;

/**
 * REST plugins and constructor arguments must not leak into the next queue job.
 */
class ApiCaller
{
    public function __construct(
        private readonly RestEnvironment $environment,
        private readonly DeploymentConfig $deployment,
        private readonly ObjectManagerInterface $consumer
    ) {
    }

    /**
     * @param Route $route
     * @param int $integrationId
     * @param array<string, mixed> $values from the address
     * @param array<string, mixed> $data the JSON body
     * @param int $storeId
     * @return mixed the answer as arrays and plain values
     * @throws \Exception
     */
    public function call(Route $route, int $integrationId, array $values, array $data, int $storeId): mixed
    {
        $loaders = spl_autoload_functions();
        try {
            $rest = $this->environment->create([
                RestEnvironment::INIT_PARAM_DEPLOYMENT_CONFIG => $this->deployment->getConfigData(),
            ]);
            $rest->get(State::class)->setAreaCode(Area::AREA_WEBAPI_REST);
            $rest->configure($rest->get(ConfigLoaderInterface::class)->load(Area::AREA_WEBAPI_REST));
            return $rest->get(RestService::class)->call($route, $integrationId, $values, $data, $storeId);
        } finally {
            ObjectManager::setInstance($this->consumer);
            // Each bootstrap registers a generator that would retain the entire REST container.
            foreach (spl_autoload_functions() as $loader) {
                if (is_array($loader) && $loader[0] instanceof Autoloader && !in_array($loader, $loaders, true)) {
                    spl_autoload_unregister($loader);
                }
            }
        }
    }
}
