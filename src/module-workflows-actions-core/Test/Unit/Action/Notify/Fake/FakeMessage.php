<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Unit\Action\Notify\Fake;

/**
 * An email of Magento 2.4.8 and later, which can have more headers
 */
class FakeMessage
{
    /** @var array<string, string> */
    public array $headers = [];

    public function getSymfonyMessage(): self
    {
        return $this;
    }

    public function getHeaders(): self
    {
        return $this;
    }

    public function addTextHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }
}
