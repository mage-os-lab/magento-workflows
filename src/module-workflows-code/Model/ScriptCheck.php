<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCode\Model;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\WorkflowsCode\Action\RunCode;

/**
 * Check references and syntax on publication. A normal draft save starts no process.
 */
class ScriptCheck implements CheckInterface
{
    public function __construct(
        private readonly Contract $contract,
        private readonly ScriptAccess $access,
        private readonly Worker $worker
    ) {
    }

    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $definition = $subject->getDefinition();
        $messages = [];
        foreach ($definition?->getSteps() ?? [] as $key => $step) {
            if (($step['type'] ?? '') !== Definition::STEP_ACTION || ($step['action'] ?? '') !== RunCode::CODE) {
                continue;
            }
            $key = (string) $key;
            if (!$this->access->allowed($context->getAuthMode() === ValidationContext::MODE_ADMIN_CONTEXT)) {
                if ($context->isDryRun()) {
                    $messages[] = ValidationMessage::error(
                        'ACTION_UNAUTHORIZED', (string) __('You need permission to use Run Code.'), $key
                    );
                }
                // The normal authorization check reports this error on save.
                continue;
            }
            if ($definition->getLoopOf($key) !== null) {
                $messages[] = ValidationMessage::error(
                    'CODE_IN_LOOP',
                    (string) __('Run Code once outside the loop and pass the list as an input.'),
                    $key
                );
                continue;
            }
            $config = (array) ($step['config'] ?? []);
            try {
                $paths = $this->contract->inputs($config['inputs'] ?? null);
                $this->checkReferences($definition, $key, $paths);
            } catch (ScriptException $e) {
                $messages[] = ValidationMessage::error('CODE_INPUT', $e->getMessage(), $key, field: 'inputs');
                continue;
            }
            $source = $config['code'] ?? null;
            if (!$subject->isEnabled() || $context->isDryRun() || !is_string($source)
                || trim($source) === '' || strlen($source) > 50000 || !$this->worker->isAvailable()
            ) {
                continue;
            }
            try {
                $this->worker->check($source);
            } catch (ScriptException $e) {
                $messages[] = ValidationMessage::error('CODE_SYNTAX', $e->getMessage(), $key, field: 'code');
            }
        }
        return $messages;
    }

    /** @param array<string, string> $paths */
    private function checkReferences(Definition $definition, string $key, array $paths): void
    {
        $before = null;
        foreach ($paths as $path) {
            if (!str_starts_with($path, 'steps.')) {
                continue;
            }
            $source = explode('.', $path, 3)[1];
            $before ??= $definition->getStepsBefore($key);
            if (!in_array($source, $before, true) || $definition->getLoopOf($source) !== null) {
                throw new ScriptException((string) __('Choose a result from an earlier step outside a loop.'));
            }
        }
    }
}
