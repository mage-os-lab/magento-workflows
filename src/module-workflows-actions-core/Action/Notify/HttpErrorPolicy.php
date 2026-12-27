<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Action\Notify;

use MageOS\Workflows\Api\ExtendedRetryInterface;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * Response handling belongs to the individual HTTP step. Scheduling and retry limits
 * remain with the engine, which knows whether this step runs in a loop.
 */
class HttpErrorPolicy
{
    private const CLIENT = 'on_client_error';
    private const SERVER = 'on_server_error';
    private const AUTO = 'auto';
    private const RETRY = 'retry';
    private const FAIL = 'fail';
    private const CONTINUE = 'continue';

    /**
     * @return list<array<string, mixed>>
     */
    public static function fields(): array
    {
        $choices = [
            ['value' => self::AUTO, 'label' => (string) __('Use the default retry rules')],
            ['value' => self::RETRY, 'label' => (string) __('Retry, then stop if it still fails')],
            ['value' => self::FAIL, 'label' => (string) __('Stop this run immediately')],
            ['value' => self::CONTINUE, 'label' => (string) __('Continue to the next step')],
        ];
        $select = ['type' => 'select', 'required' => false, 'default' => self::AUTO, 'options' => $choices];
        return [
            [
                'name' => self::CLIENT,
                'label' => (string) __('If the request is rejected (4xx)'),
                'help' => (string) __(
                    'By default a missing record (404) stops the run. Rate limits (429) use the next setting.'
                ),
            ] + $select,
            [
                'name' => self::SERVER,
                'label' => (string) __('If the service is unavailable (5xx or 429)'),
                'help' => (string) __(
                    'The default retries timeouts and 5xx errors. Only retry if repeated requests are safe.'
                ),
            ] + $select,
            [
                'name' => ExtendedRetryInterface::RETRY_WINDOW,
                'label' => (string) __('How long to keep trying'),
                'type' => 'select',
                'required' => false,
                'default' => 'standard',
                'options' => [
                    ['value' => 'standard', 'label' => (string) __('Standard retry schedule')],
                    ['value' => ExtendedRetryInterface::RETRY_DAY, 'label' => (string) __('Up to 24 hours')],
                ],
                'help' => (string) __(
                    'Standard retries after 5, 30 and 120 minutes. A loop can only retry once, right away.'
                ),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function validate(array $config): ?ActionResult
    {
        $errors = self::problems($config);
        return $errors ? ActionResult::failure(reset($errors)) : null;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, string>
     */
    public static function problems(array $config): array
    {
        $errors = [];
        foreach ([self::CLIENT, self::SERVER] as $key) {
            $value = $config[$key] ?? self::AUTO;
            if (!in_array($value, ['', self::AUTO, self::RETRY, self::FAIL, self::CONTINUE], true)) {
                $errors[$key] = (string) __('Choose how to handle HTTP errors in this step.');
            }
        }
        $window = $config[ExtendedRetryInterface::RETRY_WINDOW] ?? '';
        if (!in_array($window, ['', 'standard', ExtendedRetryInterface::RETRY_DAY], true)) {
            $errors[ExtendedRetryInterface::RETRY_WINDOW] = (string) __('Choose how long to retry this request.');
        }
        return $errors;
    }

    /**
     * Only called for HTTP error responses and connection failures. Leave authorization,
     * configuration, destination and required response checks to the action.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $output
     */
    public static function result(
        array $config,
        int $status,
        string $message,
        bool $retryByDefault,
        array $output = []
    ): ActionResult {
        $key = $status === 0 || $status === 429 || $status >= 500 ? self::SERVER : self::CLIENT;
        $mode = $config[$key] ?? self::AUTO;
        if ($mode === self::CONTINUE) {
            return ActionResult::success($output + [
                'status_code' => $status,
                'response' => [],
                'continued_after_error' => true,
            ]);
        }
        $retry = match ($mode) {
            self::RETRY => true,
            self::FAIL => false,
            default => $retryByDefault,
        };
        return ActionResult::failure($message, $retry, $output);
    }
}
