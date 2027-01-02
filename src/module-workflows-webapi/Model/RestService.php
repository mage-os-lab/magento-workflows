<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model;

use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\Webapi\Controller\Rest\ParamsOverrider;
use MageOS\Workflows\Model\Action\AdminScope;

/**
 * Calls the service behind a REST route, the way Magento's bulk API does it in
 * the queue: without a request to the own server.
 */
class RestService
{
    public function __construct(
        private readonly ObjectManagerInterface $objectManager,
        private readonly ServiceInputProcessor $inputProcessor,
        private readonly ServiceOutputProcessor $outputProcessor,
        private readonly ParamsOverrider $paramsOverrider,
        private readonly ActingIntegration $acting,
        private readonly AdminScope $adminScope,
        private readonly Registry $registry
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
        return $this->acting->run(
            $integrationId,
            fn () => $this->adminScope->run(
                fn () => $this->allowDeleting(fn () => $this->callService($route, $values, $data)),
                $storeId
            )
        );
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $data
     */
    private function callService(Route $route, array $values, array $data): mixed
    {
        if ($route->method === 'PUT') {
            $data = $this->paramsOverrider->overrideRequestBodyIdWithPathParam(
                $route->pathParameters($values),
                $data,
                $route->serviceClass,
                $route->serviceMethod
            );
        }
        $input = $this->paramsOverrider->override(array_merge($data, $values), $route->parameters);
        $arguments = $this->inputProcessor->process($route->serviceClass, $route->serviceMethod, $input);
        $answer = $this->objectManager->get($route->serviceClass)->{$route->serviceMethod}(...$arguments);
        return $this->outputProcessor->process($answer, $route->serviceClass, $route->serviceMethod);
    }

    /**
     * The REST area may delete, the queue needs Magento's flag for it
     */
    private function allowDeleting(callable $call): mixed
    {
        $before = $this->registry->registry('isSecureArea');
        $this->registry->unregister('isSecureArea');
        $this->registry->register('isSecureArea', true);
        try {
            return $call();
        } finally {
            $this->registry->unregister('isSecureArea');
            if ($before !== null) {
                $this->registry->register('isSecureArea', $before);
            }
        }
    }
}
