<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Action;

use MageOS\Workflows\Model\Connection\ServiceException;
use MageOS\Workflows\Model\Variable\PromptData;

/**
 * ai.ask — the AI picks one of the answers the merchant allows
 */
class AskAi extends AbstractAiAction
{
    private const MAX_ANSWERS = 20;
    private const MAX_ANSWER_LENGTH = 100;
    private const MAX_TOKENS = 2000;

    public function getCode(): string
    {
        return 'ai.ask';
    }

    public function getLabel(): string
    {
        return (string) __('Ask AI');
    }

    public function getDescription(): string
    {
        return (string) __(
            'An AI answers a question with one of your answers. Check the answer afterwards to decide what happens.'
        );
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'question',
                'label' => (string) __('Question'),
                'type' => 'textarea',
                'required' => true,
                'placeholder' => (string) __('Is this review angry? …'),
                'help' => $this->getPrivacyHelp(),
            ],
            [
                'name' => 'answers',
                'label' => (string) __('Possible answers'),
                'type' => 'tags',
                'required' => true,
                'default' => (string) __('yes,no'),
                'help' => (string) __('The AI picks one of these. Add one such as "unclear" if that can happen.'),
            ],
        ];
    }

    public function getOutputFields(): array
    {
        return ['answer' => (string) __('Answer of the AI')];
    }

    protected function getTextField(): string
    {
        return 'question';
    }

    /**
     * @inheritDoc
     */
    protected function ask(string $text, array $config): array
    {
        $answers = $this->getAnswers($config);
        $list = "- " . implode("\n- ", $answers);
        $instructions = "You answer a question for an online shop, as one step of an automation.\n"
            . "Reply with exactly one of these answers and nothing else:\n" . $list . "\n"
            . PromptData::EXPLANATION;
        $messages = [['role' => 'user', 'text' => $text]];
        $reply = $this->provider->ask($instructions, $messages, self::MAX_TOKENS);
        $answer = $this->findAnswer($reply, $answers);
        if ($answer === null) {
            $messages[] = ['role' => 'assistant', 'text' => $reply];
            $messages[] = ['role' => 'user', 'text' => "Reply with exactly one of these and nothing else:\n" . $list];
            $answer = $this->findAnswer($this->provider->ask($instructions, $messages, self::MAX_TOKENS), $answers);
        }
        if ($answer === null) {
            throw new ServiceException(__(
                'The AI didn\'t pick one of your answers. Ask the question more clearly or add an answer such as '
                . '"unclear".'
            ));
        }
        return ['answer' => $answer];
    }

    /**
     * @inheritDoc
     */
    protected function describe(array $output): string
    {
        return (string) __('The AI answered: %1', $output['answer']);
    }

    /**
     * @param array<string, mixed> $config
     * @return string[]
     * @throws ServiceException
     */
    private function getAnswers(array $config): array
    {
        // They become a list in the instructions, so none of them may start a new line
        $text = (string) preg_replace('/\s+/u', ' ', mb_scrub((string) $this->stringConfig($config, 'answers'), 'UTF-8'));
        $answers = array_map('trim', explode(',', $text));
        $answers = array_values(array_unique(array_filter($answers, static fn (string $text): bool => $text !== '')));
        if (count($answers) < 2 || count($answers) > self::MAX_ANSWERS) {
            throw new ServiceException(__('Enter 2 to %1 possible answers.', self::MAX_ANSWERS));
        }
        if (max(array_map('mb_strlen', $answers)) > self::MAX_ANSWER_LENGTH) {
            throw new ServiceException(
                __('A possible answer can have %1 characters at most.', self::MAX_ANSWER_LENGTH)
            );
        }
        return $answers;
    }

    /**
     * @param string[] $answers
     */
    private function findAnswer(string $reply, array $answers): ?string
    {
        if (in_array(trim($reply), $answers, true)) {
            return trim($reply);
        }
        $normalize = static fn (string $text): string => mb_strtolower(
            (string) preg_replace('/^[\s"\'`*\-.]+|[\s"\'`*.!]+$/u', '', $text)
        );
        $matches = array_filter(
            $answers,
            static fn (string $answer): bool => $normalize($answer) === $normalize($reply)
        );
        // "-1" and "1" look the same here, then it's better to ask again
        return count($matches) === 1 ? (string) reset($matches) : null;
    }
}
