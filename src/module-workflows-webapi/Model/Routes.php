<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model;

use Magento\Webapi\Model\ConfigInterface;

/**
 * The REST routes a workflow can call, by names like "POST /V1/orders/:id/comments".
 */
class Routes
{
    /** Needs a logged-in customer, which a workflow never is */
    private const CUSTOMER_ONLY = 'self';

    /**
     * Access tokens, and workflows themselves: one saved with the permissions
     * of an integration could do more than its author may
     */
    private const BLOCKED = ['Magento\\Integration\\', 'Magento\\TwoFactorAuth\\', 'MageOS\\Workflows'];

    /** @var array<string, Route>|null */
    private ?array $routes = null;

    /**
     * @param ConfigInterface $webapiConfig
     * @param string[] $blockedServices more namespaces no workflow may call
     */
    public function __construct(
        private readonly ConfigInterface $webapiConfig,
        private readonly array $blockedServices = []
    ) {
    }

    /**
     * @return array<string, Route>
     */
    public function getAll(): array
    {
        if ($this->routes === null) {
            $this->routes = [];
            foreach ($this->webapiConfig->getServices()['routes'] ?? [] as $path => $methods) {
                foreach ($methods as $method => $config) {
                    $route = new Route(
                        (string)$method,
                        rtrim((string)$path, '/'),
                        ltrim((string)$config['service']['class'], '\\'),
                        (string)$config['service']['method'],
                        array_map('strval', array_keys($config['resources'] ?? [])),
                        $config['parameters'] ?? []
                    );
                    if ($this->isCallable($route)) {
                        $this->routes[$route->getName()] = $route;
                    }
                }
            }
            uasort($this->routes, static fn (Route $a, Route $b) => [$a->path, $a->method] <=> [$b->path, $b->method]);
        }
        return $this->routes;
    }

    public function get(string $name): ?Route
    {
        return $this->getAll()[$name] ?? null;
    }

    private function isCallable(Route $route): bool
    {
        foreach (array_merge(self::BLOCKED, $this->blockedServices) as $namespace) {
            if (str_starts_with($route->serviceClass, $namespace)) {
                return false;
            }
        }
        return !in_array(self::CUSTOMER_ONLY, $route->resources, true);
    }
}
