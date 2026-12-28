<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Math\Expression;
use MageOS\Workflows\Model\Rule\Condition\CompareValue;
use MageOS\Workflows\Model\Secrets\KeyAddress;
use MageOS\Workflows\Model\Text\Filters;
use MageOS\Workflows\Model\Text\Parser;
use MageOS\Workflows\Model\Text\TextException;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * Texts whose {% if %} and {% for %} don't fit together, filters that don't
 * exist, placeholders with a typo and calculations that can't be read. Better
 * found while writing than in a customer's inbox. The same goes for stored keys
 * in a text that other people read.
 */
class TextCheck implements CheckInterface
{
    public const CODE_TEXT_INVALID = 'TEXT_INVALID';
    public const CODE_FILTER_UNKNOWN = 'TEXT_FILTER_UNKNOWN';
    public const CODE_NOT_READABLE = 'TEXT_NOT_READABLE';
    public const CODE_CALCULATION_INVALID = 'CALCULATION_INVALID';
    public const CODE_SECRET_NOT_ALLOWED = 'TEXT_SECRET_NOT_ALLOWED';
    public const CODE_SERVER_OPEN = 'TEXT_SERVER_OPEN';

    /** Looks like a placeholder or a tag, but wasn't read as one. Magento's {{var x}} is something else. */
    private const LEFTOVER = '/\{\{-?\s*\w+(?:\.|\[|\s*\|)[^{}]*\}\}|\{%-?\s*\w+[^%]*%\}/';

    public function __construct(
        private readonly Parser $parser,
        private readonly Filters $filters,
        private readonly ActionPool $actionPool,
        private readonly Expression $expression
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $messages = $this->checkConditions($this->getConditionTexts($subject->getConditionsSerialized()), null);
        foreach ($subject->getDefinition()?->getSteps() ?? [] as $stepKey => $step) {
            $stepKey = (string) $stepKey;
            $config = (array) ($step['config'] ?? []);
            array_push($messages, ...match ($step['type'] ?? null) {
                Definition::STEP_ACTION => $this->checkAction((string) ($step['action'] ?? ''), $config, $stepKey),
                Definition::STEP_APPROVAL => $this->checkTexts($config, $stepKey),
                Definition::STEP_BRANCH => $this->checkConditions(
                    $this->getConditionTexts($step['conditions_serialized'] ?? null),
                    $stepKey
                ),
                Definition::STEP_SWITCH => $this->checkConditions(
                    array_map($this->getConditionTexts(...), array_column($step['cases'], 'conditions_serialized')),
                    $stepKey
                ),
                default => [],
            });
        }
        return $messages;
    }

    /**
     * @param array<string, mixed> $config
     * @return ValidationMessage[]
     */
    private function checkAction(string $code, array $config, string $stepKey): array
    {
        $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;
        $types = $action instanceof ConfigFieldTypesInterface ? $action->getConfigFieldTypes() : [];
        $messages = [];
        if ($action !== null && KeyAddress::isOpen($action, $config)) {
            $messages[] = ValidationMessage::error(
                self::CODE_SERVER_OPEN,
                (string) __(
                    'This step sends a stored key, so write the server into its address. Variables can follow.'
                ),
                $stepKey
            );
        }
        $fields = null;
        foreach ($config as $field => $value) {
            $type = $types[$field] ?? null;
            if ($type === ConfigFieldTypesInterface::LITERAL) {
                continue;
            }
            $problems = $this->checkTexts(
                $type === ConfigFieldTypesInterface::CONDITIONS ? $this->getConditionTexts($value, true) : [$value],
                $stepKey,
                (string) $field
            );
            if ($problems === [] && $type === ConfigFieldTypesInterface::EXPRESSION) {
                $problems = $this->checkCalculation($value, $stepKey, (string) $field);
            }
            if ($this->usesSecrets($value)) {
                $fields ??= $action instanceof ActionMetadataInterface
                    ? array_column($action->getConfigForm(), null, 'name')
                    : null;
                // Without a form nobody knows what the step does with it
                if ($fields !== null && !$this->mayContainSecrets($fields[$field] ?? [])) {
                    $problems[] = $this->refuseSecret(
                        (string) __(
                            '"%1" can\'t contain a stored password or key, because other people could read it there.',
                            $fields[$field]['label'] ?? $field
                        ),
                        $stepKey,
                        (string) $field
                    );
                }
            }
            array_push($messages, ...$problems);
        }
        return $messages;
    }

    /**
     * The report of a run shows what was compared, so a condition never gets a secret
     *
     * @param array<int, mixed> $values
     * @return ValidationMessage[]
     */
    private function checkConditions(array $values, ?string $stepKey): array
    {
        $messages = $this->checkTexts($values, $stepKey);
        if ($this->usesSecrets($values)) {
            $messages[] = $this->refuseSecret(
                (string) __('A condition can\'t use a stored password or key, because other people could read it there.'),
                $stepKey
            );
        }
        return $messages;
    }

    private function usesSecrets(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->usesSecrets($item)) {
                    return true;
                }
            }
            return false;
        }
        return is_string($value) && Parser::usesSecrets($value);
    }

    /**
     * @param array<string, mixed> $field
     */
    private function mayContainSecrets(array $field): bool
    {
        return ($field['secrets'] ?? false) === true || ($field['type'] ?? null) === 'secret';
    }

    private function refuseSecret(string $problem, ?string $stepKey, ?string $field = null): ValidationMessage
    {
        return ValidationMessage::error(self::CODE_SECRET_NOT_ALLOWED, $problem, $stepKey, field: $field);
    }

    /**
     * @param array<int|string, mixed> $texts
     * @return ValidationMessage[]
     */
    private function checkTexts(array $texts, ?string $stepKey, ?string $field = null): array
    {
        $messages = [];
        foreach ($texts as $text) {
            if (is_array($text)) {
                array_push($messages, ...$this->checkTexts($text, $stepKey, $field));
                continue;
            }
            if (!is_string($text)) {
                continue;
            }
            try {
                $nodes = $this->parser->parse($text);
            } catch (TextException $e) {
                $messages[] = ValidationMessage::error(
                    self::CODE_TEXT_INVALID,
                    $e->getMessage(),
                    $stepKey,
                    field: $field
                );
                continue;
            }
            foreach ($this->findUnknownFilters($nodes) as $filter) {
                $messages[] = ValidationMessage::warning(
                    self::CODE_FILTER_UNKNOWN,
                    (string) __('There is no filter "%1", so it changes nothing.', $filter),
                    $stepKey,
                    field: $field
                );
            }
            foreach ($this->findLeftovers($nodes) as $leftover) {
                $messages[] = ValidationMessage::warning(
                    self::CODE_NOT_READABLE,
                    (string) __('%1 can\'t be read and stays in the text as it is.', mb_substr($leftover, 0, 80)),
                    $stepKey,
                    field: $field
                );
            }
        }
        return $messages;
    }

    /**
     * What a placeholder will contain is unknown, but it is always a single
     * value. With {% if %} even the calculation itself is only known in a run.
     *
     * @return ValidationMessage[]
     */
    private function checkCalculation(mixed $calculation, string $stepKey, string $field): array
    {
        if (!is_string($calculation) || trim($calculation) === '') {
            return [];
        }
        $text = '';
        foreach ($this->parser->parse(Expression::unquotePlaceholders($calculation)) as $node) {
            if (is_array($node) && $node[0] !== 'output') {
                return [];
            }
            $text .= is_array($node) ? '"{{ ' . addcslashes($node[1], '"\\') . ' }}"' : $node;
        }
        try {
            $this->expression->parse($text);
        } catch (\InvalidArgumentException $e) {
            return [ValidationMessage::error(
                self::CODE_CALCULATION_INVALID,
                $e->getMessage(),
                $stepKey,
                field: $field
            )];
        }
        return [];
    }

    /**
     * The values of a condition tree that may contain placeholders
     *
     * @param bool $isSearch in a search every value may, otherwise only those of "Compare a value"
     * @return array<int, mixed>
     */
    private function getConditionTexts(mixed $serialized, bool $isSearch = false): array
    {
        $texts = [];
        $collect = static function (mixed $node) use (&$collect, &$texts, $isSearch): void {
            if (!is_array($node)) {
                return;
            }
            if (isset($node['conditions'])) {
                array_map($collect, (array) $node['conditions']);
            } elseif ($isSearch || ($node['type'] ?? null) === CompareValue::class) {
                $texts[] = $node['value'] ?? null;
            }
        };
        $collect(is_string($serialized) ? json_decode($serialized, true) : null);
        return $texts;
    }

    /**
     * @param array<int, mixed> $nodes
     * @return string[]
     */
    private function findLeftovers(array $nodes): array
    {
        $leftovers = [];
        foreach ($nodes as $node) {
            if (is_string($node)) {
                preg_match_all(self::LEFTOVER, $node, $matches);
                array_push($leftovers, ...$matches[0]);
                continue;
            }
            foreach ($node[0] === 'output' ? [] : $this->getBlocks($node) as $block) {
                array_push($leftovers, ...$this->findLeftovers($block));
            }
        }
        return array_values(array_unique($leftovers));
    }

    /**
     * The texts inside {% if %} or {% for %}
     *
     * @param array<int, mixed> $node
     * @return array<int, array<int, mixed>>
     */
    private function getBlocks(array $node): array
    {
        return $node[0] === 'if' ? array_column($node[1], 1) : [$node[4], $node[5]];
    }

    /**
     * @param array<int, mixed> $nodes
     * @return string[]
     */
    private function findUnknownFilters(array $nodes): array
    {
        $unknown = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if ($node[0] === 'output') {
                foreach ($node[2] as [$name]) {
                    if (!$this->filters->exists($name)) {
                        $unknown[] = $name;
                    }
                }
                continue;
            }
            foreach ($this->getBlocks($node) as $block) {
                array_push($unknown, ...$this->findUnknownFilters($block));
            }
        }
        return array_values(array_unique($unknown));
    }
}
