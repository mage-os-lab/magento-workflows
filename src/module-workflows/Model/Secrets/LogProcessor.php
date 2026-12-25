<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Secrets;

use Monolog\LogRecord;

/**
 * Keeps stored keys out of the shop's log files, whoever writes the message:
 * a workflow step, the mail server's error or an HTTP client.
 *
 * Does nothing in a process that hasn't read a key.
 */
class LogProcessor
{
    public function __construct(
        private readonly SecretMask $secretMask
    ) {
    }

    /**
     * @param array<string, mixed>|LogRecord $record an array up to Monolog 2
     * @return array<string, mixed>|LogRecord
     */
    public function __invoke($record)
    {
        if ($this->secretMask->isEmpty()) {
            return $record;
        }
        $message = $this->secretMask->hide((string)$record['message']);
        $context = $this->clean((array)$record['context']);
        if ($record instanceof LogRecord) {
            return $record->with(message: $message, context: $context);
        }
        return ['message' => $message, 'context' => $context] + $record;
    }

    /**
     * @param array<int|string, mixed> $data
     * @return array<int|string, mixed>
     */
    private function clean(array $data): array
    {
        array_walk_recursive($data, function (mixed &$value): void {
            if (is_string($value)) {
                $value = $this->secretMask->hide($value);
            } elseif ($value instanceof \Throwable || $value instanceof \Stringable) {
                $text = (string)$value;
                $clean = $this->secretMask->hide($text);
                $value = $clean === $text ? $value : $clean;
            }
        });
        return $data;
    }
}
