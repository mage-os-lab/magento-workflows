<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCode\Model;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Filesystem\Driver\File;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * A fresh, short-lived process with no inherited application environment.
 * Only the deployment can select the executable. Source and data go to stdin.
 */
class Worker
{
    private const NODE = 'workflows/javascript/node';
    private const SOURCE_BYTES = 50000;
    private const INPUT_BYTES = 262144;
    private const OUTPUT_BYTES = 50000;
    private const TIMEOUT_SECONDS = 5.0;

    public function __construct(
        private readonly DeploymentConfig $deployment,
        private readonly File $files
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->node() !== null;
    }

    /**
     * Compile without evaluating top-level code or calling the exported function.
     */
    public function check(string $source): void
    {
        $result = $this->request('check', $source, []);
        if (($result['ok'] ?? false) !== true) {
            throw ScriptException::forReason('unavailable');
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{output: array<string, mixed>, logs: list<string>}
     */
    public function run(string $source, array $input): array
    {
        $result = $this->request('run', $source, $input);
        $output = $result['output'] ?? null;
        $logs = $result['logs'] ?? null;
        if (!$output instanceof \stdClass || !is_array($logs) || !array_is_list($logs) || count($logs) > 100
            || count(array_filter($logs, 'is_string')) !== count($logs)
        ) {
            throw ScriptException::forReason('output');
        }
        // A JSON object with numeric keys (or no keys at all) must never be
        // accepted as a list. Only an array can supply rows to a loop.
        $fields = get_object_vars($output);
        foreach ($fields as $name => $field) {
            if ($field instanceof \stdClass) {
                throw ScriptException::forReason('output');
            }
            if (is_array($field)) {
                $fields[$name] = array_map(
                    static fn (mixed $row): mixed => $row instanceof \stdClass ? get_object_vars($row) : $row,
                    $field
                );
            }
        }
        return ['output' => $fields, 'logs' => $logs];
    }

    private function node(): ?string
    {
        $node = $this->deployment->get(self::NODE);
        if (!is_string($node) || !str_starts_with($node, '/') || str_contains($node, "\0")
            || !function_exists('proc_open') || !function_exists('getenv') || !$this->files->isFile($node)
        ) {
            return null;
        }
        foreach (['quickjs-emscripten-core', '@jitl/quickjs-wasmfile-release-sync'] as $package) {
            if (!$this->files->isReadable(dirname(__DIR__) . '/runner/node_modules/' . $package . '/package.json')) {
                return null;
            }
        }
        return $node;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function request(string $operation, string $source, array $input): array
    {
        if (trim($source) === '' || strlen($source) > self::SOURCE_BYTES || str_contains($source, "\0")) {
            throw ScriptException::forReason('source');
        }
        $node = $this->node();
        if ($node === null) {
            throw ScriptException::forReason('unavailable');
        }
        try {
            $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
            $values = json_encode((object) $input, $flags, 32);
            if (strlen($values) > self::INPUT_BYTES) {
                throw ScriptException::forReason('input');
            }
            $payload = '{"operation":"' . $operation . '","source":' . json_encode($source, $flags)
                . ',"input":' . $values . '}';
        } catch (\JsonException) {
            throw ScriptException::forReason('input');
        }

        $response = $this->invoke($node, $payload);
        try {
            $result = json_decode($response, false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ScriptException::forReason('output');
        }
        if (!$result instanceof \stdClass) {
            throw ScriptException::forReason('output');
        }
        if (is_string($result->error ?? null)) {
            throw ScriptException::forReason($result->error);
        }
        return get_object_vars($result);
    }

    private function invoke(string $node, string $payload): string
    {
        $directory = dirname(__DIR__) . '/runner';
        // False explicitly removes these names from Symfony Process's inherited environment.
        // phpcs:ignore Magento2.Security.Superglobal.SuperglobalUsageError -- Only names are read, to deny inheritance.
        $environment = array_fill_keys(array_keys(getenv() + $_ENV + $_SERVER), false);
        $response = '';
        try {
            $process = new Process([
                $node, '--permission', '--allow-fs-read=' . $directory,
                '--no-addons', '--max-old-space-size=64', 'worker.mjs',
            ], $directory, $environment, $payload, self::TIMEOUT_SECONDS);
            $process->disableOutput();
            $status = $process->run(static function (string $type, string $bytes) use (&$response): void {
                if ($type === Process::OUT) {
                    if (strlen($response) + strlen($bytes) > self::OUTPUT_BYTES) {
                        throw ScriptException::forReason('size');
                    }
                    $response .= $bytes;
                }
            });
            if ($status !== 0 || $response === '') {
                throw ScriptException::forReason('unavailable');
            }
            return $response;
        } catch (ProcessTimedOutException) {
            throw ScriptException::forReason('timeout');
        } catch (ScriptException $e) {
            throw $e;
        } catch (\Throwable) {
            throw ScriptException::forReason('unavailable');
        } finally {
            if (isset($process)) {
                $process->stop(0);
            }
        }
    }
}
