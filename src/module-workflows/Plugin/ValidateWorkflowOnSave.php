<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Plugin;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\ValidatorException;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Lifecycle\IncompleteWorkflowException;
use MageOS\Workflows\Model\ResourceModel\Workflow as WorkflowResource;
use MageOS\Workflows\Model\ResourceModel\WorkflowDraft;
use MageOS\Workflows\Model\Secrets\SecretReferences;
use MageOS\Workflows\Model\Validation\Check\ActionAuthorizationCheck;
use MageOS\Workflows\Model\Validation\Check\ReportQueryCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationContextResolver;
use MageOS\Workflows\Model\Validation\ValidationResultRegistry;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Validation\WorkflowValidator;
use MageOS\Workflows\Model\WorkflowFactory;
use Psr\Log\LoggerInterface;

/**
 * Checks a workflow whenever it is saved, no matter if by the editor, the REST API,
 * an import or a template. Runs that have started are never checked again.
 *
 * Only when something changed that the checks look at, or when the workflow is
 * turned on. Turning off always works, even if the module of an action is gone.
 *
 * Turning a workflow on or off needs a permission of its own. A trial run is not
 * "on".
 *
 * Warnings don't stop anything. They are in the ValidationResultRegistry for
 * whoever wants to show them.
 */
class ValidateWorkflowOnSave
{
    private const ACL_ENABLE = 'MageOS_Workflows::enable';

    public function __construct(
        private readonly WorkflowValidator $validator,
        private readonly ValidationContextResolver $contextResolver,
        private readonly WorkflowFactory $workflowFactory,
        private readonly WorkflowResource $workflowResource,
        private readonly ValidationResultRegistry $resultRegistry,
        private readonly LoggerInterface $logger,
        private readonly AuthorizationInterface $authorization,
        private readonly SecretReferences $secretReferences,
        private readonly WorkflowDraft $draftResource
    ) {
    }

    /**
     * @return array{0: WorkflowInterface}
     * @throws AuthorizationException when the author may not turn it on or off, or not use one of its actions
     * @throws ValidatorException when the definition or conditions are invalid
     */
    public function beforeSave(WorkflowRepositoryInterface $subject, WorkflowInterface $workflow): array
    {
        $stored = $this->getStored($workflow);
        $isEnabled = (int) $workflow->getStatus() === WorkflowInterface::STATUS_ENABLED;
        $wasEnabled = (int) $stored?->getStatus() === WorkflowInterface::STATUS_ENABLED;
        if ($isEnabled !== $wasEnabled
            && $this->contextResolver->resolve()->getAuthMode() === ValidationContext::MODE_ADMIN_CONTEXT
            && !$this->authorization->isAllowed(self::ACL_ENABLE)
        ) {
            throw new AuthorizationException(__('You don\'t have permission to turn workflows on or off.'));
        }
        $this->secretReferences->assertMayChange($this->getFields($workflow), ...($stored === null ? [] : [
            $this->getFields($stored),
            // Whoever applies a draft didn't make the changes in it
            $this->draftResource->get((int) $stored->getWorkflowId())['settings'] ?? [],
        ]));
        if ($stored !== null
            && !($isEnabled && !$wasEnabled) // it may be unable to run since it was stored
            && !$this->validationRelevantFieldsChanged($stored, $workflow)
        ) {
            return [$workflow];
        }

        $result = $this->validator->validate(
            new ValidationSubject(
                $workflow->getDefinition(),
                $workflow->getConditionsSerialized(),
                $workflow->getTriggerType(),
                $workflow->getTriggerRef(),
                $workflow->getEntityType(),
                $workflow->getFanOut(),
                $isEnabled,
                $workflow->getWebsiteIds()
            ),
            $this->resolveContext($workflow)
        );
        $this->resultRegistry->set($result);

        foreach ($result->getWarnings() as $warning) {
            $this->logger->info(sprintf(
                'Workflow validation warning [%s]%s: %s',
                $warning->getCode(),
                $warning->getStepKey() !== null ? sprintf(' (step "%s")', $warning->getStepKey()) : '',
                $warning->getMessage()
            ));
        }

        if ($result->hasErrors()) {
            if ($result->hasErrorWithCode(ActionAuthorizationCheck::CODE_ACTION_UNAUTHORIZED)) {
                throw new AuthorizationException(__(
                    '%1',
                    implode(' ', $this->errorTexts($result->getErrors()))
                ));
            }
            if ($result->hasErrorWithCode(ReportQueryCheck::CODE)) {
                // A failed trial leaves the saved draft in place. Point the editor to the report.
                throw new IncompleteWorkflowException($result->getMessages());
            }
            throw new ValidatorException(__(
                'The workflow can\'t be saved. %1',
                implode(' ', $this->errorTexts($result->getErrors()))
            ));
        }

        return [$workflow];
    }

    /**
     * A digest can do less than other workflows, see ProfileCheck
     */
    private function resolveContext(WorkflowInterface $workflow): ValidationContext
    {
        $base = $this->contextResolver->resolve();
        $kind = $workflow->getAggregation() !== null
            ? ValidationContext::KIND_AGGREGATED
            : ValidationContext::KIND_STANDARD;

        return new ValidationContext(
            $base->getAuthMode(),
            $kind,
            $base->isDryRun(),
            $workflow->getEntityType(),
            publishing: $workflow->getStatus() === WorkflowInterface::STATUS_ENABLED
        );
    }

    /**
     * @return array<string, string|null>
     */
    private function getFields(WorkflowInterface $workflow): array
    {
        return [
            'trigger_type' => $workflow->getTriggerType(),
            'trigger_ref' => $workflow->getTriggerRef(),
            'entity_type' => $workflow->getEntityType(),
            'conditions_serialized' => $workflow->getConditionsSerialized(),
            'definition' => $workflow->getDefinition(),
        ];
    }

    private function getStored(WorkflowInterface $workflow): ?WorkflowInterface
    {
        if (!$workflow->getWorkflowId()) {
            return null;
        }
        $stored = $this->workflowFactory->create();
        $this->workflowResource->load($stored, $workflow->getWorkflowId());

        return $stored->getWorkflowId() ? $stored : null;
    }

    /**
     * A name change alone requires no validation. A change to the websites affects report results.
     */
    private function validationRelevantFieldsChanged(WorkflowInterface $prior, WorkflowInterface $workflow): bool
    {
        return $prior->getDefinition() !== $workflow->getDefinition()
            || ($prior->getConditionsSerialized() ?? '') !== ($workflow->getConditionsSerialized() ?? '')
            || ($prior->getFanOut() ?? '') !== ($workflow->getFanOut() ?? '')
            || ($prior->getAggregation() ?? '') !== ($workflow->getAggregation() ?? '')
            || $prior->getTriggerType() !== $workflow->getTriggerType()
            || $prior->getTriggerRef() !== $workflow->getTriggerRef()
            || $prior->getWebsiteIds() !== $workflow->getWebsiteIds()
            || $prior->getEntityType() !== $workflow->getEntityType();
    }

    /**
     * @param \MageOS\Workflows\Api\Data\ValidationMessageInterface[] $errors
     * @return string[]
     */
    private function errorTexts(array $errors): array
    {
        return array_map([ValidationMessage::class, 'toText'], $errors);
    }
}
