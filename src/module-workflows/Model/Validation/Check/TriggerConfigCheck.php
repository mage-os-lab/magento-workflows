<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Trigger\TriggerSettings;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * The settings of the start: a whole number within its limits, and one that lets the workflow start.
 */
class TriggerConfigCheck implements CheckInterface
{
    public const CODE_TRIGGER_CONFIG_INVALID = 'TRIGGER_CONFIG_INVALID';
    public const CODE_TRIGGER_OFF = 'TRIGGER_OFF';

    public function __construct(
        private readonly TriggerSettings $triggerSettings
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $event = (string) $subject->getTriggerRef();
        if ($subject->getTriggerType() !== WorkflowInterface::TRIGGER_TYPE_EVENT
            || $this->triggerSettings->getField($event) === null
        ) {
            return [];
        }
        $form = $this->triggerSettings->getForm($event);
        $config = $subject->getDefinition()?->getTriggerConfig();
        if ($form === null || $config === null) {
            return [];
        }

        foreach ($form['fields'] as $field) {
            $value = $config[$field['name']] ?? '';
            $number = is_scalar($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
            if ($value !== '' && ($number === false || $number < $field['min'] || $number > $field['max'])) {
                return [ValidationMessage::error(self::CODE_TRIGGER_CONFIG_INVALID, (string) __(
                    '"%1" needs a whole number from %2 to %3.',
                    $field['label'],
                    $field['min'],
                    $field['max']
                ))];
            }
        }
        if ($this->triggerSettings->getValue($event, $config) > 0) {
            return [];
        }
        $message = (string) __(
            'Enter a number for "%1". Without one the workflow never starts.',
            $form['fields'][0]['label']
        );

        return [$subject->isEnabled()
            ? ValidationMessage::error(self::CODE_TRIGGER_OFF, $message)
            : ValidationMessage::warning(self::CODE_TRIGGER_OFF, $message)];
    }
}
