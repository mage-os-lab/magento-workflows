<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use Magento\Framework\Phrase;
use MageOS\WorkflowsApprovals\Model\Exception\ApprovalDecisionException;

/**
 * Checks the note and the values that come with a decision. They end up in the data
 * of the run, so only values the step asks for get through, and only plain ones.
 */
class DecisionPayloadValidator
{
    public const MAX_KEYS = 20;
    public const MAX_BYTES = 8192;
    public const MAX_NOTE_LENGTH = 4000;

    /**
     * @throws ApprovalDecisionException CODE_NOTE_TOO_LONG
     */
    public function validateNote(?string $note): void
    {
        if ($note !== null && mb_strlen($note) > self::MAX_NOTE_LENGTH) {
            throw new ApprovalDecisionException(
                ApprovalDecisionException::CODE_NOTE_TOO_LONG,
                new Phrase('The note is too long (max %1 characters).', [self::MAX_NOTE_LENGTH])
            );
        }
    }

    /**
     * Check the values and turn them into the type the step asks for
     *
     * @param array<string, mixed> $payload
     * @param array<int, array<int|string, mixed>>|null $declaration payload_fields of the step
     * @param bool $isApproved a rejection doesn't need the required values
     * @return array<string, mixed>
     * @throws ApprovalDecisionException
     */
    public function validate(array $payload, ?array $declaration, bool $isApproved): array
    {
        if (count($payload) > self::MAX_KEYS) {
            throw new ApprovalDecisionException(
                ApprovalDecisionException::CODE_PAYLOAD_TOO_MANY_KEYS,
                new Phrase('The payload has too many keys (max %1).', [self::MAX_KEYS])
            );
        }
        foreach ($payload as $key => $value) {
            if (!is_scalar($value)) {
                throw new ApprovalDecisionException(
                    ApprovalDecisionException::CODE_PAYLOAD_NOT_FLAT,
                    new Phrase('Payload field "%1" must be a scalar value.', [(string) $key])
                );
            }
        }
        if (strlen((string) json_encode($payload)) > self::MAX_BYTES) {
            throw new ApprovalDecisionException(
                ApprovalDecisionException::CODE_PAYLOAD_TOO_LARGE,
                new Phrase('The payload exceeds the %1-byte limit.', [self::MAX_BYTES])
            );
        }

        if ($declaration === null) {
            if ($payload !== []) {
                throw new ApprovalDecisionException(
                    ApprovalDecisionException::CODE_PAYLOAD_NOT_ACCEPTED,
                    new Phrase('This gate accepts no payload; only a note may be supplied.')
                );
            }
            return [];
        }

        $declared = [];
        foreach ($declaration as $field) {
            if (is_array($field) && isset($field['key'])) {
                $declared[(string) $field['key']] = $field;
            }
        }

        foreach (array_keys($payload) as $key) {
            if (!isset($declared[(string) $key])) {
                throw new ApprovalDecisionException(
                    ApprovalDecisionException::CODE_PAYLOAD_UNKNOWN_KEY,
                    new Phrase('Payload field "%1" is not declared by this gate.', [(string) $key])
                );
            }
        }

        $coerced = [];
        foreach ($payload as $key => $value) {
            $coerced[(string) $key] = $this->coerce($value, $declared[(string) $key]);
        }

        if ($isApproved) {
            foreach ($declared as $key => $field) {
                if (($field['required'] ?? false) === true && !array_key_exists($key, $coerced)) {
                    throw new ApprovalDecisionException(
                        ApprovalDecisionException::CODE_PAYLOAD_REQUIRED_MISSING,
                        new Phrase('"%1" is missing.', [$field['label'] ?? $key])
                    );
                }
            }
        }

        return $coerced;
    }

    /**
     * @param array<string, mixed> $field
     * @throws ApprovalDecisionException when the value doesn't fit the type
     */
    private function coerce(mixed $value, array $field): string|int|float|bool
    {
        switch ($field['type'] ?? '') {
            case 'string':
                if (is_string($value)) {
                    return $value;
                }
                if (is_bool($value)) {
                    return $value ? 'true' : 'false';
                }
                return (string) $value;

            case 'number':
                if (is_int($value) || is_float($value)) {
                    return $value;
                }
                if (is_string($value) && is_numeric($value)) {
                    return $value + 0;
                }
                break;

            case 'boolean':
                if (is_bool($value)) {
                    return $value;
                }
                if ($value === 1 || $value === 0) {
                    return $value === 1;
                }
                if (is_string($value)) {
                    $lower = strtolower($value);
                    if (in_array($lower, ['true', '1'], true)) {
                        return true;
                    }
                    // The REST API turns every value into a text, and false into an empty one
                    if (in_array($lower, ['false', '0', ''], true)) {
                        return false;
                    }
                }
                break;
        }

        $label = [$field['label'] ?? $field['key']];
        throw new ApprovalDecisionException(
            ApprovalDecisionException::CODE_PAYLOAD_TYPE_MISMATCH,
            ($field['type'] ?? '') === 'boolean'
                ? new Phrase('"%1" must be yes or no.', $label)
                : new Phrase('"%1" must be a number.', $label)
        );
    }
}
