<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Action;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\BatchCapableActionInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\NeedsSetupInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Connection\ServiceException;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\WorkflowsAi\Model\Provider;

/**
 * A step that sends a text to the AI provider. It changes nothing in the shop,
 * so a test asks the AI, too, and shows its real answer.
 */
abstract class AbstractAiAction extends AbstractAction implements
    SimulateableActionInterface,
    BatchCapableActionInterface,
    ConfigFieldTypesInterface,
    DescribesOutputInterface,
    NeedsSetupInterface
{
    private const MAX_LENGTH = 20000;
    /** A test of a loop shows more items, but the first ones tell enough */
    private const TESTED_ITEMS = 3;

    public function __construct(
        protected readonly Provider $provider
    ) {
    }

    public function getGroup(): string
    {
        return (string) __('AI');
    }

    /**
     * @inheritDoc
     */
    public function getMissingSetup(): ?array
    {
        return $this->provider->isAvailable() ? null : [
            'text' => (string) __('Needs an AI provider. None is set up yet.'),
            'path' => 'adminhtml/system_config/edit/section/mageos_ai',
            'resource' => 'MageOS_AiBase::configuration',
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, string> the output
     * @throws ServiceException
     */
    abstract protected function ask(string $text, array $config): array;

    /**
     * The setting with the text for the AI
     */
    abstract protected function getTextField(): string;

    /**
     * What the run page of a test says
     *
     * @param array<string, string> $output
     */
    abstract protected function describe(array $output): string;

    /**
     * @inheritDoc
     */
    public function getConfigFieldTypes(): array
    {
        return [$this->getTextField() => self::PROMPT];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $text = $this->stringConfig($config, $this->getTextField());
        if ($text === null) {
            return $this->missingConfig($this->getTextField());
        }
        if (mb_strlen($text) > self::MAX_LENGTH) {
            return ActionResult::failure((string) __(
                'The text for the AI has %1 characters, %2 are possible. Insert fewer or shorter values.',
                mb_strlen($text),
                self::MAX_LENGTH
            ));
        }
        try {
            return ActionResult::success($this->ask($text, $config));
        } catch (ServiceException $e) {
            return ActionResult::failure($e->getMessage(), $e->isTemporary());
        }
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $reason = match (true) {
            !$this->provider->isAllowed() => __('Ask the AI. This test doesn\'t, because you may not use AI steps.'),
            $ctx instanceof ExecutionContext && $ctx->getIteration() >= self::TESTED_ITEMS
                => __('Ask the AI. A test does that for the first %1 items only.', self::TESTED_ITEMS),
            default => null,
        };
        if ($reason !== null) {
            return $this->simulated((string) $reason, array_fill_keys(array_keys($this->getOutputFields()), ''));
        }
        $result = $this->execute($ctx, $config);

        return $result->isSuccess()
            ? $this->simulated($this->describe($result->getOutput()), $result->getOutput())
            : $result;
    }

    /**
     * The form stays open during setup. Keep the privacy advice visible in either state.
     */
    protected function getPrivacyHelp(): string
    {
        return (string) __(
            'This text and the values in it are sent to your AI provider, also in a test. Insert only what it needs to '
            . 'know.'
        );
    }
}
