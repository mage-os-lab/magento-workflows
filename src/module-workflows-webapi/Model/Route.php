<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model;

/**
 * One REST route from a webapi.xml.
 */
class Route
{
    /**
     * @param string $method
     * @param string $path
     * @param string $serviceClass
     * @param string $serviceMethod
     * @param string[] $resources permissions it needs, all of them
     * @param array<string, array<string, mixed>> $parameters fixed input values
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $serviceClass,
        public readonly string $serviceMethod,
        public readonly array $resources,
        public readonly array $parameters = []
    ) {
    }

    public function getName(): string
    {
        return $this->method . ' ' . $this->path;
    }

    public function sendsData(): bool
    {
        return $this->method === 'POST' || $this->method === 'PUT';
    }

    /**
     * @return string[] names of the parts that start with a colon
     */
    public function getPlaceholders(): array
    {
        preg_match_all('#/:(\w+)#', $this->path, $matches);
        return $matches[1];
    }

    /**
     * Magento uses the last path parameter to override the ID in a PUT body.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function pathParameters(array $values): array
    {
        $path = [];
        foreach ($this->getPlaceholders() as $name) {
            $path[$name] = $values[$name];
        }
        return $path;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function getAddress(array $values): string
    {
        return (string)preg_replace_callback(
            '#/:(\w+)#',
            static fn (array $match) => '/' . rawurlencode((string)($values[$match[1]] ?? '')),
            $this->path
        );
    }
}
