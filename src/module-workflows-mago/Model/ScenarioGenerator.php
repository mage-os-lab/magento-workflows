<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Model;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\DryRun\SimulationContextFactory;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Rule\ConditionEvaluator;
use MageOS\WorkflowsAi\Model\Draft\ConditionCatalog;
use MageOS\WorkflowsAi\Model\Provider;
use MagoAssistant\Mago\Service\Ai\Client;

/**
 * Ask the chat service to pick boundary cases, then check both with the actual
 * condition evaluator. No record lookup, action preview or chat history here.
 */
class ScenarioGenerator
{
    private const INSTRUCTIONS = <<<'PROMPT'
Choose two contrasting test cases. Reply with only a JSON object {"match":[...],"miss":[...]}.
"choices" gives the number of ordered positions per field. For each case supply one integer per field
in order, starting at index 0 and strictly below its count. A comparison [field,operator,position]
compares the chosen index of that field to the specified position. "all" means every child must equal
expected, "any" means at least one must equal expected. match must make the whole rule true and miss
must make it false. Prefer the boundary itself and a neighbor. Keep unrelated choices the same.
For {"choices":[3],"rule":{"all":[[0,">",1]],"expected":true}} use {"match":[2],"miss":[1]}.
If impossible return {}.
PROMPT;

    public function __construct(
        private readonly RecordAccess $records,
        private readonly ConditionCatalog $catalog,
        private readonly Client $client,
        private readonly Provider $provider,
        private readonly SimulationContextFactory $contexts,
        private readonly ConditionEvaluator $evaluator
    ) {
    }

    /**
     * @return array{labels: array<string, string>, match: array<string, string>, miss: array<string, string>}
     * @throws LocalizedException
     */
    public function generate(string $entity, string $conditions): array
    {
        $this->records->assertAllowed($entity);
        $tree = strlen($conditions) <= 16384 ? json_decode($conditions, true, 16) : null;
        $catalog = is_array($tree) ? $this->catalog->get($entity) : null;
        $choices = $catalog === null ? null : ScenarioChoices::prepare($tree, $catalog);
        if ($choices === null) {
            throw new LocalizedException(__(
                'Try conditions on numbers or choices such as order total or status. You can also test manually.'
            ));
        }

        $this->provider->reserveRequest();
        try {
            $reply = $this->client->chat($this->client->resolve(), [
                ['role' => 'system', 'content' => self::INSTRUCTIONS],
                ['role' => 'user', 'content' => json_encode($choices->question(), JSON_THROW_ON_ERROR)],
            ], []);
        } catch (\Exception) {
            throw new LocalizedException(__('The assistant couldn’t answer. Try again or test manually.'));
        }
        $text = trim($reply['content']);
        if (str_starts_with($text, '```json') && str_ends_with($text, '```')) {
            $text = substr($text, 7, -3);
        }
        $answer = strlen($text) <= 2048 ? json_decode($text, true, 4) : null;
        $match = $choices->values($answer['match'] ?? null);
        $miss = $choices->values($answer['miss'] ?? null);
        if ($match === null || $miss === null || $match === $miss
            || !$this->matches($entity, $conditions, $match)
            || $this->matches($entity, $conditions, $miss)
        ) {
            throw new LocalizedException(__(
                'The assistant couldn’t find both outcomes. Check for conflicting conditions or test manually.'
            ));
        }
        return ['labels' => $choices->labels(), 'match' => $match, 'miss' => $miss];
    }

    /**
     * @param array<string, string> $values
     */
    private function matches(string $entity, string $conditions, array $values): bool
    {
        $context = $this->contexts->create(0, $entity, 0, 0, $values, '');
        return $this->evaluator->evaluateSerialized($conditions, $entity, $context, false);
    }
}
