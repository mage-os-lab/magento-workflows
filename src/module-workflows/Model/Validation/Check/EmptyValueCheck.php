<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\PreviewsEmailInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Text\Parser;
use MageOS\Workflows\Model\Text\TextException;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * An email that counts on a value that can be empty: "The reason:" followed by nothing, because nobody has to write
 * a note when they decide, or "Your code:" for somebody who already got one.
 */
class EmptyValueCheck implements CheckInterface
{
    public const CODE_NOTE = 'EMAIL_NOTE_EMPTY';
    public const CODE_COUPON = 'EMAIL_COUPON_EMPTY';

    private const VALUE = '/^steps\.(\w+)\.(note|coupon_code|cart_url)$/D';

    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly Parser $parser
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $messages = [];
        $definition = $subject->isEnabled() ? $subject->getDefinition() : null;
        foreach ($definition?->getSteps() ?? [] as $stepKey => $step) {
            $code = (string) ($step['action'] ?? '');
            if (!$this->actionPool->has($code) || !$this->actionPool->get($code) instanceof PreviewsEmailInterface) {
                continue;
            }
            foreach (array_filter((array) ($step['config'] ?? []), 'is_string') as $field => $text) {
                foreach ($this->findPlainValues($text) as [$fromKey, $value]) {
                    $problem = match (true) {
                        !$definition->hasStep($fromKey) => null,
                        $value === 'note' => $this->checkNote($definition, $fromKey, (string) $stepKey),
                        default => $this->checkCoupon($definition, $fromKey, (string) $stepKey),
                    };
                    if ($problem !== null) {
                        $messages[$stepKey . $field] = ValidationMessage::warning(
                            $value === 'note' ? self::CODE_NOTE : self::CODE_COUPON,
                            $problem,
                            (string) $stepKey,
                            field: (string) $field
                        );
                    }
                }
            }
        }
        return array_values($messages);
    }

    /**
     * After a rejection that needs a note there is one
     */
    private function checkNote(Definition $definition, string $approvalKey, string $stepKey): ?string
    {
        $approval = $definition->getStep($approvalKey);
        $path = [...$definition->getStepsBefore($stepKey), $stepKey];
        $isAlwaysWritten = !empty($approval['config']['reject_needs_note'])
            && !in_array($approval['on_approved'] ?? null, $path, true)
            && !in_array($approval['on_timeout'] ?? null, $path, true);

        return $approval['type'] !== Definition::STEP_APPROVAL || $isAlwaysWritten ? null : (string) __(
            'The email uses the note about the decision, and it can be empty. Say what stands there'
            . ' then, or show the sentence only when there is a note.'
        );
    }

    /**
     * With "Only one code per person" there is no second code. A check before the email can ask for one.
     */
    private function checkCoupon(Definition $definition, string $couponKey, string $stepKey): ?string
    {
        if (trim((string) ($definition->getStep($couponKey)['config']['once_per'] ?? '')) === '') {
            return null;
        }
        foreach ($definition->getStepsBefore($stepKey) as $key) {
            $step = $definition->getStep($key);
            if (in_array($step['type'], [Definition::STEP_BRANCH, Definition::STEP_SWITCH], true)
                && str_contains((string) json_encode($step), 'steps.' . $couponKey . '.coupon_code')
            ) {
                return null;
            }
        }
        return (string) __(
            'Whoever already has a code gets no new one, but the email goes out anyway, without a code. Check first'
            . ' whether there is a new code.'
        );
    }

    /**
     * @return array<int, array{string, string}> step and name of the value
     */
    private function findPlainValues(string $text): array
    {
        if (!str_contains($text, 'steps.')) {
            return [];
        }
        try {
            $nodes = $this->parser->parse($text);
        } catch (TextException) {
            return []; // TextCheck says so
        }
        $values = [];
        foreach ($nodes as $node) {
            // Whoever wrote {% if steps.ask.note %} or "| default" has thought about it
            if (is_array($node) && $node[0] === 'output' && preg_match(self::VALUE, trim($node[1]), $match)
                && !in_array('default', array_column($node[2], 0), true)
            ) {
                $values[] = [$match[1], $match[2]];
            }
        }
        return $values;
    }
}
