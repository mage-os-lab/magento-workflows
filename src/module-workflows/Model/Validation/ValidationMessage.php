<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation;

use MageOS\Workflows\Api\Data\ValidationMessageInterface;

/**
 * Immutable validation finding. See ValidationMessageInterface.
 */
class ValidationMessage implements ValidationMessageInterface
{
    public function __construct(
        private readonly string $severity,
        private readonly string $code,
        private readonly string $message,
        private readonly ?string $stepKey = null,
        private readonly ?string $edge = null,
        private readonly string $stepName = '',
        private readonly ?string $field = null
    ) {
    }

    /**
     * @param string|null $field name of the setting of the step
     */
    public static function error(
        string $code,
        string $message,
        ?string $stepKey = null,
        ?string $edge = null,
        ?string $field = null
    ): self {
        return new self(self::SEVERITY_ERROR, $code, $message, $stepKey, $edge, field: $field);
    }

    /**
     * @param string|null $field name of the setting of the step
     */
    public static function warning(
        string $code,
        string $message,
        ?string $stepKey = null,
        ?string $edge = null,
        ?string $field = null
    ): self {
        return new self(self::SEVERITY_WARNING, $code, $message, $stepKey, $edge, field: $field);
    }

    public function withStepName(string $stepName): self
    {
        return new self(
            $this->severity,
            $this->code,
            $this->message,
            $this->stepKey,
            $this->edge,
            $stepName,
            $this->field
        );
    }

    /**
     * For places that don't show the message at its step: 'Step "Send Email": …'
     */
    public static function toText(ValidationMessageInterface $message): string
    {
        $text = rtrim($message->getMessage(), '.') . '.';

        return $message instanceof self && $message->stepName !== ''
            ? (string) __('Step "%1": %2', $message->stepName, $text)
            : $text;
    }

    /**
     * For the editor
     *
     * @return array<string, string|null>
     */
    public static function toArray(ValidationMessageInterface $message): array
    {
        return [
            'severity' => $message->getSeverity(),
            'code' => $message->getCode(),
            'message' => $message->getMessage(),
            'step_key' => $message->getStepKey(),
            'edge' => $message->getEdge(),
            'field' => $message instanceof self ? $message->getField() : null,
        ];
    }

    public function getSeverity(): string
    {
        return $this->severity;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getStepKey(): ?string
    {
        return $this->stepKey;
    }

    public function getEdge(): ?string
    {
        return $this->edge;
    }

    /**
     * The setting of the step that is wrong, null when it is about the whole step
     */
    public function getField(): ?string
    {
        return $this->field;
    }
}
