<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation;

use MageOS\Workflows\Api\Data\ValidationMessageInterface;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\Check\StructuralCheck;

/**
 * Checks a workflow before it is saved, whoever saves it: a plugin calls this in
 * WorkflowRepository::save(). Runs never pass here, so a new check can't break one
 * that has started.
 *
 * A definition that can't be read ends the list of checks, the others need it. Checks
 * that say what is missing come first.
 */
class WorkflowValidator
{
    /**
     * @param CheckInterface[] $checks ordered check pool (di.xml)
     * @param CheckInterface[] $publishChecks read-only trials after permissions and configuration passed
     */
    public function __construct(
        private readonly StepNames $stepNames,
        private readonly array $checks = [],
        private readonly array $publishChecks = []
    ) {
        foreach ([...$this->checks, ...$this->publishChecks] as $name => $check) {
            if (!$check instanceof CheckInterface) {
                throw new \InvalidArgumentException(
                    sprintf('Validation check "%s" must implement %s', (string) $name, CheckInterface::class)
                );
            }
        }
    }

    public function validate(ValidationSubject $subject, ValidationContext $context): ValidationResult
    {
        $messages = [];
        foreach ($this->checks as $check) {
            foreach ($check->check($subject, $context) as $message) {
                $messages[] = $message;
            }
            if ($check instanceof StructuralCheck && $subject->getDefinition() === null) {
                break;
            }
        }
        if ($context->isPublishing() && $subject->isEnabled() && !$context->isDryRun()
            && ($messages === [] || !(new ValidationResult($messages))->hasErrors())
        ) {
            foreach ($this->publishChecks as $check) {
                array_push($messages, ...$check->check($subject, $context));
            }
        }
        return new ValidationResult($this->nameSteps($messages, $subject->getDefinitionJson()));
    }

    /**
     * @param ValidationMessageInterface[] $messages
     * @return ValidationMessageInterface[]
     */
    private function nameSteps(array $messages, string $definitionJson): array
    {
        // Not the parsed one, it can be unfinished
        $definition = $messages === [] ? [] : (array) json_decode($definitionJson, true);
        foreach ($messages as $index => $message) {
            $key = $message->getStepKey();
            $step = $key === null ? null : $definition['steps'][$key] ?? null;
            if ($message instanceof ValidationMessage && is_array($step)) {
                $title = $definition['ui']['nodes'][$key]['title'] ?? '';
                $messages[$index] = $message->withStepName(
                    $this->stepNames->getName($step, is_string($title) ? $title : '')
                );
            }
        }
        return $messages;
    }
}
