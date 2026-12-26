<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Action;

use MageOS\Workflows\Model\Variable\PromptData;

/**
 * ai.generate_text — the AI writes a text for the next steps
 */
class GenerateText extends AbstractAiAction
{
    private const LENGTHS = [
        'short' => ['words' => 50, 'tokens' => 2000],
        'medium' => ['words' => 200, 'tokens' => 4000],
        'long' => ['words' => 800, 'tokens' => 8000],
    ];

    public function getCode(): string
    {
        return 'ai.generate_text';
    }

    public function getLabel(): string
    {
        return (string) __('Generate Text');
    }

    public function getDescription(): string
    {
        return (string) __('An AI writes a text that the next steps can use, such as a draft for a reply.');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'prompt',
                'label' => (string) __('What should the AI write?'),
                'type' => 'textarea',
                'required' => true,
                'placeholder' => (string) __('Write a friendly reply to this review: …'),
                'help' => $this->getPrivacyHelp(),
            ],
            [
                'name' => 'length',
                'label' => (string) __('Length'),
                'type' => 'select',
                'required' => true,
                'default' => 'medium',
                'options' => [
                    ['value' => 'short', 'label' => (string) __('One or two sentences')],
                    ['value' => 'medium', 'label' => (string) __('One or two paragraphs')],
                    ['value' => 'long', 'label' => (string) __('Up to a page')],
                ],
            ],
        ];
    }

    public function getOutputFields(): array
    {
        return ['text' => (string) __('Text from the AI')];
    }

    protected function getTextField(): string
    {
        return 'prompt';
    }

    /**
     * @inheritDoc
     */
    protected function ask(string $text, array $config): array
    {
        $length = self::LENGTHS[$this->stringConfig($config, 'length') ?? ''] ?? self::LENGTHS['medium'];
        $instructions = 'You write texts for an online shop, as one step of an automation. Nobody checks the text '
            . "before it is used.\n"
            . "Do the task and reply with the finished text only: no introduction, no remarks, no Markdown.\n"
            . "Write in the language of the task, unless it names another one.\n"
            . 'Write ' . $length['words'] . " words at most.\n"
            . PromptData::EXPLANATION;

        $messages = [['role' => 'user', 'text' => $text]];

        return ['text' => $this->provider->ask($instructions, $messages, $length['tokens'])];
    }

    /**
     * @inheritDoc
     */
    protected function describe(array $output): string
    {
        return (string) __('The AI wrote: %1', $output['text']);
    }
}
