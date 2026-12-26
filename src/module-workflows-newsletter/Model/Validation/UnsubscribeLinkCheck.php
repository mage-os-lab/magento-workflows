<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Model\Validation;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\WorkflowsNewsletter\Model\UnsubscribeLink;

/**
 * An email to many customers is mostly advertising, and that needs a way out. Only a hint: a workflow can't
 * know whether it's about a new law instead.
 */
class UnsubscribeLinkCheck implements CheckInterface
{
    public const CODE = 'EMAIL_WITHOUT_UNSUBSCRIBE_LINK';

    /** The address of a customer or a subscriber */
    private const CUSTOMER = '/\{\{\s*(trigger|item)\.(\w+_)?email\b/';

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $definition = $subject->getDefinition();
        $messages = [];
        foreach ($definition?->getSteps() ?? [] as $stepKey => $step) {
            $config = (array) ($step['config'] ?? []);
            if (($step['action'] ?? null) !== 'notify.email'
                || !is_string($config['to'] ?? null)
                || preg_match(self::CUSTOMER, $config['to'], $match) !== 1
                || !($match[1] === 'item'
                    ? $this->isLoopOverCustomers($definition, (string) $stepKey)
                    : $this->isForManyCustomers($subject))
            ) {
                continue;
            }
            $text = $config[($config['content'] ?? 'text') === 'html' ? 'body_html' : 'body'] ?? null;
            // The text of an email template is somewhere else
            if (($config['content'] ?? 'text') !== 'template' && is_string($text)
                && !filter_var($config['subscribers_only'] ?? false, FILTER_VALIDATE_BOOLEAN)
                && !str_contains($text, UnsubscribeLink::FIELD)
            ) {
                $messages[] = ValidationMessage::warning(
                    self::CODE,
                    (string) __(
                        'This email goes to many customers. If it is advertising, add the value "Unsubscribe link".'
                    ),
                    (string) $stepKey
                );
            }
        }
        return $messages;
    }

    private function isLoopOverCustomers(Definition $definition, string $stepKey): bool
    {
        $steps = $definition->getSteps();
        $list = (string) ($steps[(string) $definition->getLoopOf($stepKey)]['list'] ?? '');

        return ($steps[explode('.', $list)[1] ?? '']['action'] ?? null) === 'data.find_customers';
    }

    /**
     * A schedule runs for every record it finds
     */
    private function isForManyCustomers(ValidationSubject $subject): bool
    {
        return ($subject->getTriggerType() === WorkflowInterface::TRIGGER_TYPE_SCHEDULE
                || (string) $subject->getFanOut() !== '')
            && in_array(
                $subject->getEntityType(),
                [HydrationProviderInterface::TYPE_CUSTOMER, 'newsletter_subscriber'],
                true
            );
    }
}
