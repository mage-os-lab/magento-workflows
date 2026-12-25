<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Stub;

use Magento\Framework\Mail\Template\TransportBuilder;

/**
 * Records the emails instead of sending them.
 */
class FakeTransportBuilder extends TransportBuilder
{
    /** @var array<int, array<string, mixed>> */
    public array $sent = [];
    public ?\Throwable $throwOnSend = null;
    /** @var array<string, mixed> */
    private array $mail = [];

    public function __construct()
    {
    }

    public function setTemplateIdentifier($templateIdentifier): self
    {
        $this->mail = ['template' => $templateIdentifier];
        return $this;
    }

    public function setTemplateOptions($templateOptions): self
    {
        return $this;
    }

    public function setTemplateVars($templateVars): self
    {
        $this->mail['vars'] = $templateVars;
        return $this;
    }

    public function setFromByScope($from, $scopeId = null): self
    {
        $this->mail['from'] = $from;
        return $this;
    }

    public function addTo($address, $name = ''): self
    {
        $this->mail['to'] = $address;
        return $this;
    }

    public function getTransport()
    {
        return $this;
    }

    public function sendMessage(): void
    {
        if ($this->throwOnSend !== null) {
            throw $this->throwOnSend;
        }
        $this->sent[] = $this->mail;
    }
}
