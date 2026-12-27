<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Authorization\RoleLocatorInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\Phrase;
use MageOS\AiBase\Api\AiClientFactoryInterface;
use MageOS\AiBase\Api\AiClientInterface;
use MageOS\AiBase\Api\ChatRequestBuilderInterfaceFactory;
use MageOS\AiBase\Api\Data\ChatRequestInterface;
use MageOS\AiBase\Api\Data\ChatResponseInterface;
use MageOS\AiBase\Api\Data\FinishReason;
use MageOS\AiBase\Exceptions\AiAuthenticationException;
use MageOS\AiBase\Exceptions\AiContentFilteredException;
use MageOS\AiBase\Exceptions\AiInvalidRequestException;
use MageOS\AiBase\Exceptions\AiRateLimitedException;
use MageOS\AiBase\Exceptions\AiServiceException;
use MageOS\AiBase\Exceptions\AiTransientException;
use MageOS\Workflows\Model\Action\DailyLimit;
use MageOS\Workflows\Model\Connection\ServiceException;
use Psr\Log\LoggerInterface;

/**
 * Asks the AI provider that is set up in MageOS_AiBase, within the limits of the shop.
 */
class Provider
{
    public const SETUP_PATH = 'adminhtml/system_config/edit/section/mageos_ai/from_workflows/1';
    public const SETUP_RESOURCE = 'MageOS_AiBase::configuration';

    private const CONFIG_SERVICE = 'mageos_workflows/ai/service';
    private const CONFIG_LIMIT = 'mageos_workflows/ai/requests_per_day';
    private const CONSUMER = 'MageOS_WorkflowsAi';
    private const MODULE = 'MageOS_AiBase';
    private const RESOURCE = 'MageOS_Workflows::action_ai';

    /**
     * The client factory is a proxy: Magento switches off MageOS_AiBase without asking, and all other steps
     * have to work without it
     */
    public function __construct(
        private readonly AiClientFactoryInterface $clientFactory,
        private readonly ChatRequestBuilderInterfaceFactory $requestBuilderFactory,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly DailyLimit $dailyLimit,
        private readonly LoggerInterface $logger,
        private readonly ModuleManager $moduleManager,
        private readonly RoleLocatorInterface $roleLocator,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * A test really asks the AI. Whoever may not add such a step can't ask with a test either
     *
     * Runs in the background have no user and were checked when saving.
     */
    public function isAllowed(): bool
    {
        return !$this->roleLocator->getAclRoleId() || $this->authorization->isAllowed(self::RESOURCE);
    }

    public function isAvailable(): bool
    {
        try {
            $this->getClient();
        } catch (ServiceException $e) {
            return false;
        }
        return true;
    }

    /**
     * What to do when isAvailable() is false
     */
    public function getSetupHint(): string
    {
        try {
            $this->getClient();
        } catch (ServiceException $e) {
            return $e->getMessage();
        }
        return '';
    }

    /**
     * @param array<int, array{role: 'user'|'assistant', text: string}> $messages the conversation, the newest last
     * @param int $maxTokens for the answer. Models that think first need some of them for that.
     * @param int|null $seconds how long the whole answer may take, null for a short one
     * @throws ServiceException
     */
    public function ask(string $instructions, array $messages, int $maxTokens, ?int $seconds = null): string
    {
        $client = $this->getClient();
        $builder = $this->requestBuilderFactory->create()->withSystemMessage($instructions);
        foreach ($messages as $message) {
            $builder = $message['role'] === 'user'
                ? $builder->withUserMessage($message['text'])
                : $builder->withAssistantMessage($message['text']);
        }
        $this->reserveRequest();
        try {
            $options = ['max_tokens' => $maxTokens];
            $answer = $seconds === null
                ? $client->chat($builder->build(), $options)
                : $this->stream($client, $builder->build(), $options, $seconds);
        } catch (ServiceException $e) {
            throw $e;
        } catch (LocalizedException $e) {
            throw $this->explain($e);
        }
        if ($answer->getFinishReason() === FinishReason::Length) {
            throw new ServiceException(__('The AI wrote too much and was cut off. Ask for less.'));
        }
        if ($answer->getFinishReason() === FinishReason::ContentFilter) {
            throw new ServiceException(__('The AI provider refused to answer because of what the text contains.'));
        }
        $text = trim($answer->getText());
        if ($text === '') {
            throw new ServiceException(__('The AI gave no answer.'), true);
        }
        return $text;
    }

    /**
     * Whoever tries out descriptions and tests in the admin has a limit of their own, so running workflows go on
     *
     * @throws ServiceException when it's one too many
     */
    public function reserveRequest(): void
    {
        $limit = (int) $this->scopeConfig->getValue(self::CONFIG_LIMIT);
        $isTrial = (bool) $this->roleLocator->getAclRoleId();
        if ($limit <= 0 || $this->dailyLimit->take($isTrial ? 'ai_trial' : 'ai', 1, $limit)) {
            return;
        }
        throw new ServiceException($isTrial
            ? __(
                'Descriptions and tests made %1 AI requests today, more aren\'t allowed. Running workflows are not '
                . 'affected. The limit is under Stores > Configuration > Mage-OS > Workflows > AI.',
                $limit
            )
            : __(
                'Your workflows made %1 AI requests today, more aren\'t allowed. The limit is under Stores > '
                . 'Configuration > Mage-OS > Workflows > AI.',
                $limit
            )
        );
    }

    /**
     * A long answer arrives in pieces. Without them the connection would look dead and be closed.
     *
     * @param array<string, mixed> $options
     * @throws LocalizedException
     */
    private function stream(
        AiClientInterface $client,
        ChatRequestInterface $request,
        array $options,
        int $seconds
    ): ChatResponseInterface {
        $end = microtime(true) + $seconds;
        $stream = $client->streamChat($request, $options);
        foreach ($stream as $ignored) {
            if (microtime(true) > $end) {
                throw new ServiceException(__('The AI took too long to answer. Please try again.'), true);
            }
        }
        return $stream->getReturn();
    }

    /**
     * Every step list and form ends up here, so nothing but this exception may come out
     *
     * @throws ServiceException says what to do before the AI can be used
     */
    private function getClient(): AiClientInterface
    {
        if (!$this->moduleManager->isEnabled(self::MODULE)) {
            throw new ServiceException(__('The module %1 is switched off. AI steps need it.', self::MODULE));
        }
        $serviceId = (string) $this->scopeConfig->getValue(self::CONFIG_SERVICE);
        try {
            return $serviceId === ''
                ? $this->clientFactory->create(null, self::CONSUMER)
                : $this->clientFactory->createById($serviceId, self::CONSUMER);
        } catch (LocalizedException $e) {
            throw new ServiceException($serviceId === ''
                ? __(
                    'No AI provider is set up. Add one, or complete the one you have, under Stores > Configuration > '
                    . 'Mage-OS > AI Configuration > Services.'
                )
                : __(
                    'The AI provider that workflows use was removed, switched off or isn\'t complete. Check it under '
                    . 'Stores > Configuration > Mage-OS > AI Configuration, or choose another one there under '
                    . 'Workflows > AI.'
                ), false, false, $e);
        } catch (\Throwable $e) {
            $cause = $e instanceof \Exception ? $e : null;
            if ($e instanceof \InvalidArgumentException) {
                // The library of the provider says what is wrong with the key or the address
                throw new ServiceException(__(
                    'The AI provider can\'t be used: %1 Change it under Stores > Configuration > Mage-OS > AI '
                    . 'Configuration > Services.',
                    $e->getMessage()
                ), false, false, $cause);
            }
            $this->logger->error('Workflows can\'t use the AI provider: ' . $e->getMessage());
            throw new ServiceException(
                __('The AI provider can\'t be used. The log has the details.'),
                false,
                false,
                $cause
            );
        }
    }

    private function explain(LocalizedException $e): ServiceException
    {
        $isTemporary = $e instanceof AiRateLimitedException || $e instanceof AiTransientException;
        if (!$isTemporary) {
            $this->logger->error('Workflow AI request failed: ' . $e->getMessage());
        }
        return new ServiceException(
            match (true) {
                $e instanceof AiAuthenticationException => __(
                    'The AI provider doesn\'t accept the key. Enter the current one under Stores > Configuration > '
                    . 'Mage-OS > AI Configuration.'
                ),
                $e instanceof AiRateLimitedException => __(
                    'The AI provider gets too many requests at the moment, or your account there has no credit left.'
                ),
                $e instanceof AiTransientException => __('The AI provider doesn\'t answer at the moment.'),
                $e instanceof AiContentFilteredException => __(
                    'The AI provider refused to answer because of what the text contains.'
                ),
                $e instanceof AiInvalidRequestException => __(
                    'The AI provider can\'t work with this request. Maybe the text is too long or the model no longer '
                    . 'exists. The log has the details.'
                ),
                $e instanceof AiServiceException => __('The AI provider answered with an error. The log has the details.'),
                default => new Phrase('%1', [$e->getMessage()]),
            },
            $isTemporary,
            false,
            $e
        );
    }
}
