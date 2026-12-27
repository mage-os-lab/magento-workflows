<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCode\Action;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\BatchCapableActionInterface;
use MageOS\Workflows\Api\ChecksConfigInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\ConfiguredListsInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\NeedsSetupInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsCode\Model\Contract;
use MageOS\WorkflowsCode\Model\ScriptAccess;
use MageOS\WorkflowsCode\Model\ScriptException;
use MageOS\WorkflowsCode\Model\Worker;

/**
 * Transforms explicitly selected data. No workflow expressions are evaluated
 * in the source or either field map, even in a test or a recovered run.
 */
class RunCode extends AbstractAction implements
    BatchCapableActionInterface,
    ChecksConfigInterface,
    ConfigFieldTypesInterface,
    ConfiguredListsInterface,
    NeedsSetupInterface,
    SimulateableActionInterface
{
    public const CODE = 'flow.run_code';

    public function __construct(
        private readonly Contract $contract,
        private readonly Worker $worker,
        private readonly ScriptAccess $access
    ) {
    }

    public function getCode(): string
    {
        return self::CODE;
    }

    public function getLabel(): string
    {
        return (string) __('Run Code');
    }

    public function getGroup(): string
    {
        return (string) __('Flow');
    }

    public function getDescription(): string
    {
        return (string) __('Use JavaScript to turn selected values into new results for later steps.');
    }

    public function getAclResource(): ?string
    {
        return ScriptAccess::RESOURCE;
    }

    public function getMissingSetup(): ?array
    {
        return $this->worker->isAvailable() ? null : [
            'text' => ScriptException::forReason('unavailable')->getMessage(),
            'path' => '',
            'resource' => ScriptAccess::RESOURCE,
        ];
    }

    public function getConfigFieldTypes(): array
    {
        return array_fill_keys(['inputs', 'outputs', 'code'], self::LITERAL);
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'inputs', 'label' => (string) __('Inputs'), 'type' => 'textarea', 'local_only' => true,
                'required' => true, 'default' => '{}',
                'help' => (string) __('Give selected values names. The script receives only these fields.'),
            ],
            [
                'name' => 'outputs', 'label' => (string) __('Results'), 'type' => 'textarea', 'local_only' => true,
                'required' => true, 'default' => '{"value":"number"}',
                'help' => (string) __('Declare each result and its type so later steps can use it.'),
            ],
            [
                'name' => 'code', 'label' => (string) __('JavaScript'), 'type' => 'textarea', 'local_only' => true,
                'required' => true,
                'help' => (string) __('Export a default function of input. Return one object with the declared results.'),
            ],
        ];
    }

    public function getOutputFields(): array
    {
        return ['console' => (string) __('Console log')];
    }

    public function getConfiguredOutputFields(array $config): array
    {
        $fields = [];
        foreach ($this->declared($config) as $field => $type) {
            $fields[$field] = $field;
        }
        return $fields + $this->getOutputFields();
    }

    public function getConfiguredLists(array $config): array
    {
        $lists = [];
        foreach ($this->declared($config) as $name => $type) {
            if (is_array($type)) {
                $lists[$name] = array_keys($type[0]);
            } elseif (str_ends_with($type, '[]')) {
                $lists[$name] = [];
            }
        }
        return $lists;
    }

    /**
     * Drafts can still have incomplete declarations.
     *
     * @param array<string, mixed> $config
     * @return array<string, string|array{0: array<string, string>}>
     */
    private function declared(array $config): array
    {
        try {
            return $this->contract->outputs($config['outputs'] ?? null);
        } catch (ScriptException) {
            return [];
        }
    }

    public function findConfigProblems(array $config): array
    {
        $problems = [];
        try {
            $this->contract->outputs($config['outputs'] ?? null);
        } catch (ScriptException $e) {
            $problems['outputs'] = $e->getMessage();
        }
        $source = $config['code'] ?? null;
        if (!is_string($source) || trim($source) === '' || strlen($source) > 50000 || str_contains($source, "\0")) {
            $problems['code'] = ScriptException::forReason('source')->getMessage();
        } elseif (!$this->worker->isAvailable()) {
            $problems['code'] = ScriptException::forReason('unavailable')->getMessage();
        }
        return $problems;
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->transform($ctx, $config, false);
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->transform($ctx, $config, true);
    }

    /** @param array<string, mixed> $config */
    private function transform(ExecutionContextInterface $ctx, array $config, bool $preview): ActionResultInterface
    {
        if (!$this->access->allowed($preview && !$ctx->getExecution()->getExecutionId())) {
            return ActionResult::failure((string) __('You need permission to use Run Code.'));
        }
        if ($ctx->resolvePath('loop.index') !== null) {
            return ActionResult::failure((string) __('Run Code once outside the loop and pass the list as an input.'));
        }
        try {
            $paths = $this->contract->inputs($config['inputs'] ?? null);
            $shape = $this->contract->outputs($config['outputs'] ?? null);
            $source = $config['code'] ?? null;
            if (!is_string($source)) {
                throw ScriptException::forReason('source');
            }
            $result = $this->worker->run($source, array_map($ctx->resolvePath(...), $paths));
            $this->contract->assertOutput($shape, $result['output']);
            $output = $result['output'] + ['console' => implode("\n", $result['logs'])];
            return $preview
                ? $this->simulated((string) __('Calculated the declared results.'), $output)
                : ActionResult::success($output);
        } catch (ScriptException $e) {
            return ActionResult::failure($e->getMessage());
        }
    }
}
