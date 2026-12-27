<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation;

use MageOS\Workflows\Model\Definition\Definition;

/**
 * What is checked: the definition, the conditions and, if known, what else belongs to the workflow.
 * Checks that need the rest do nothing without it.
 *
 * getDefinition() is null if the definition can't be parsed. StructuralCheck reports that.
 */
class ValidationSubject
{
    private bool $parsed = false;

    private ?Definition $definition = null;

    private ?string $parseError = null;

    /**
     * @param int[] $websiteIds A workflow without a selection runs on all websites.
     */
    public function __construct(
        private readonly string $definitionJson,
        private readonly ?string $conditionsSerialized = null,
        private readonly ?string $triggerType = null,
        private readonly ?string $triggerRef = null,
        private readonly ?string $entityType = null,
        private readonly ?string $fanOut = null,
        private readonly bool $enabled = false,
        private readonly array $websiteIds = []
    ) {
    }

    /** @return int[] */
    public function getWebsiteIds(): array
    {
        return $this->websiteIds;
    }

    public function getDefinitionJson(): string
    {
        return $this->definitionJson;
    }

    public function getConditionsSerialized(): ?string
    {
        return $this->conditionsSerialized;
    }

    public function getTriggerType(): ?string
    {
        return $this->triggerType;
    }

    public function getTriggerRef(): ?string
    {
        return $this->triggerRef;
    }

    public function getEntityType(): ?string
    {
        return $this->entityType;
    }

    /**
     * Raw fan-out clause JSON ({relation, cap}), or null when the workflow does
     * not fan out.
     */
    public function getFanOut(): ?string
    {
        return $this->fanOut;
    }

    /**
     * Is the workflow being saved as enabled, so that it must be able to run?
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Parsed definition, or null when the JSON is structurally invalid
     */
    public function getDefinition(): ?Definition
    {
        $this->parse();
        return $this->definition;
    }

    /**
     * Parse failure message, or null when the definition parsed cleanly
     */
    public function getParseError(): ?string
    {
        $this->parse();
        return $this->parseError;
    }

    private function parse(): void
    {
        if ($this->parsed) {
            return;
        }
        $this->parsed = true;
        try {
            $this->definition = Definition::fromJson($this->definitionJson);
        } catch (\InvalidArgumentException $e) {
            $this->parseError = $e->getMessage();
        }
    }
}
