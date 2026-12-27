<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCode\Model;

/**
 * Errors cross the worker boundary by category only. A guest exception can
 * contain the full record, so neither its text nor its trace is returned.
 */
class ScriptException extends \RuntimeException
{
    public static function forReason(string $reason): self
    {
        $message = match ($reason) {
            'unavailable' => __('Ask your administrator to set up the JavaScript worker on this server.'),
            'source' => __('Enter JavaScript of up to 50,000 bytes.'),
            'syntax' => __('Check the JavaScript syntax and remove any imports.'),
            'export' => __('Export a default function that accepts input.'),
            'input' => __('Choose fewer or smaller inputs. Their data can use up to 256 KB.'),
            'output' => __('Return one object with the declared fields and plain JSON values.'),
            'size' => __('Reduce the result and console log to 50,000 bytes and at most 100 log lines.'),
            'timeout' => __('The script took too long. Use fewer records or shorten the calculation.'),
            default => __('The JavaScript stopped. Check the calculation, its inputs and the 10 MB memory limit.'),
        };
        return new self((string) $message);
    }
}
