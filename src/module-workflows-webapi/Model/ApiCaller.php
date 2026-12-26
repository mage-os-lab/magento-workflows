<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model;

use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Category\Authorization as CategoryAuthorization;
use Magento\Catalog\Model\Product\Authorization as ProductAuthorization;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Model\Page\Authorization as PageAuthorization;
use Magento\Framework\App\Area;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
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
class ApiCaller
{
    public function __construct(
        private readonly ObjectManagerInterface $objectManager,
        private readonly ConfigLoaderInterface $configLoader,
        private readonly ServiceInputProcessor $inputProcessor,
        private readonly ServiceOutputProcessor $outputProcessor,
        private readonly ParamsOverrider $paramsOverrider,
        private readonly ActingIntegration $acting,
        private readonly AdminScope $adminScope,
        private readonly ProductAuthorization $productAuthorization,
        private readonly CategoryAuthorization $categoryAuthorization,
        private readonly PageAuthorization $pageAuthorization,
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
                $values,
                $data,
                $route->serviceClass,
                $route->serviceMethod
            );
        }
        $input = $this->paramsOverrider->override(array_merge($data, $values), $route->parameters);
        $arguments = $this->inputProcessor->process($route->serviceClass, $route->serviceMethod, $input);
        $this->checkDesign($arguments);
        $answer = $this->getService($route->serviceClass)->{$route->serviceMethod}(...$arguments);
        return $this->outputProcessor->process($answer, $route->serviceClass, $route->serviceMethod);
    }

    /**
     * The REST area can have its own version of a service. The one for customers
     * doesn't let everybody choose the customer group.
     */
    private function getService(string $class): object
    {
        $restArea = $this->configLoader->load(Area::AREA_WEBAPI_REST);
        return $this->objectManager->get($restArea['preferences'][$class] ?? $class);
    }

    /**
     * Magento asks for these permissions with plugins that only the REST area has
     *
     * @param mixed[] $arguments
     */
    private function checkDesign(array $arguments): void
    {
        foreach ($arguments as $argument) {
            if ($argument instanceof ProductInterface) {
                $this->productAuthorization->authorizeSavingOf($argument);
            } elseif ($argument instanceof CategoryInterface) {
                $this->categoryAuthorization->authorizeSavingOf($argument);
            } elseif ($argument instanceof PageInterface) {
                $this->pageAuthorization->authorizeFor($argument);
            }
        }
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
