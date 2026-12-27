<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\ConfiguredListsInterface;
use MageOS\Workflows\Api\ConfiguredRecordsInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Definition\StepReferences;
use MageOS\Workflows\Model\Text\Parser;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/** Changing a report or script must not turn a downstream total into a plausible zero. */
class ResultFieldsCheck implements CheckInterface
{
    public const CODE = 'RESULT_FIELD_MISSING';

    public function __construct(
        private readonly ActionPool $actions,
        private readonly StepNames $names,
        private readonly Parser $parser
    ) {
    }

    /** @inheritDoc */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $definition = $subject->getDefinition();
        if ($definition === null || (!$subject->isEnabled() && !$context->isDryRun())) {
            return [];
        }
        $columns = $this->columns($definition);
        if ($columns === []) {
            return [];
        }
        $messages = [];
        foreach ($definition->getSteps() as $key => $step) {
            $key = (string) $key;
            $loops = $definition->getEnclosingLoops($key);
            $aliases = [];
            foreach (array_reverse($loops) as $position => $loop) {
                $list = trim((string) ($definition->getStep($loop)['list'] ?? ''));
                $aliases[$position === 0 ? 'item' : 'loop.parent'] = $list . '.0';
            }
            $fields = StepReferences::byField($step, $aliases, $this->parser);
            if (($step['action'] ?? '') === 'flow.sum') {
                $row = trim((string) ($step['config']['list'] ?? '')) . '.0';
                $field = trim((string) ($step['config']['field'] ?? ''));
                if (!empty($columns[$row]) && preg_match('/^[\w-]*$/D', $field)) {
                    $fields['field'] = [$row . '.' . $field];
                }
            }
            foreach ($fields as $field => $paths) {
                foreach ($paths as $path) {
                    $problem = $this->problem($definition, $columns, $path, $field === 'list');
                    if ($problem !== null) {
                        $messages[] = ValidationMessage::error(self::CODE, $problem, $key, field: (string) $field);
                        break;
                    }
                }
            }
        }
        return $messages;
    }

    /** @param array<string, array<string, mixed>> $columns */
    private function problem(Definition $definition, array $columns, string $path, bool $needsList): ?string
    {
        $parts = explode('.', $path, 6);
        if (count($parts) < 3) {
            return null;
        }
        $root = 'steps.' . $parts[1];
        // The resolver treats "first" as the first entry of items, including lists returned from a script.
        if ($parts[2] === 'first' && isset($columns[$root . '.items.0'])) {
            array_splice($parts, 2, 1, ['items', '0']);
        }
        if (isset($parts[3]) && ctype_digit($parts[3])) {
            $parts[3] = '0';
        }
        $parent = $root;
        foreach (array_slice($parts, 2, 3) as $name) {
            if (isset($columns[$parent]) && !isset($columns[$parent][$name])) {
                return $name === '' ? (string) __('Choose the column to add up.') : (string) __(
                    '“%1” is missing from “%2”. Add it back there or choose another value here.',
                    $name,
                    $this->names->getNameIn($definition, $parts[1])
                );
            }
            $parent .= '.' . $name;
        }
        if ($needsList && isset($columns[$root]) && !isset($columns[$parent . '.0'])) {
            return (string) __('“%1” is a single value. Choose a list instead.', $parts[2]);
        }
        return null;
    }

    /**
     * Only actions that guarantee a known shape can say a field is missing without a sample.
     * An incomplete query or script already has an error of its own.
     *
     * @return array<string, array<string, mixed>>
     */
    private function columns(Definition $definition): array
    {
        $columns = [];
        foreach ($definition->getSteps() as $key => $step) {
            $code = (string) ($step['action'] ?? '');
            $action = $this->actions->has($code) ? $this->actions->get($code) : null;
            $config = (array) ($step['config'] ?? []);
            $prefix = 'steps.' . $key;
            if ($action instanceof ConfiguredRecordsInterface) {
                $fields = $action->getConfiguredRecordFields($config);
                if ($fields !== []) {
                    $columns[$prefix . '.items.0'] = $fields;
                }
            } elseif ($action instanceof ConfiguredListsInterface) {
                $fields = $action->getConfiguredOutputFields($config);
                if ($fields === $action->getOutputFields()) {
                    continue;
                }
                $columns[$prefix] = $fields;
                foreach ($action->getConfiguredLists($config) as $list => $names) {
                    $columns[$prefix . '.' . $list . '.0'] = array_fill_keys($names, true);
                }
            }
        }
        return $columns;
    }
}
