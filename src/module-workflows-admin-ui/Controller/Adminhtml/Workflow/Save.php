<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\Data\WorkflowInterfaceFactory;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\Validation\ValidationResultRegistry;
use Psr\Log\LoggerInterface;

/**
 * Saves the form with the JSON of the steps. The editor on the canvas saves with
 * SaveJson.
 *
 * WorkflowRepositoryInterface::save() checks everything, see
 * \MageOS\Workflows\Plugin\ValidateWorkflowOnSave. This only shows what it says.
 *
 * @method \Magento\Framework\App\Request\Http getRequest()
 */
class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    /**
     * DataPersistor key under which posted form data survives a failed save,
     * so the edit form (DataProvider) can restore the merchant's input.
     */
    public const PERSISTOR_KEY = 'mageos_workflow';

    public function __construct(
        Action\Context $context,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly WorkflowInterfaceFactory $workflowFactory,
        private readonly DataPersistorInterface $dataPersistor,
        private readonly ValidationResultRegistry $validationResultRegistry,
        private readonly WorkflowLifecycle $lifecycle,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        /** @var Redirect $resultRedirect */
        $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);

        $data = $this->getRequest()->getPostValue();
        if (!$data) {
            return $resultRedirect->setPath('mageos_workflows/workflow/index');
        }

        $workflowId = !empty($data['workflow_id']) ? (int) $data['workflow_id'] : null;

        try {
            $workflow = $workflowId
                ? $this->workflowRepository->getById($workflowId)
                : $this->workflowFactory->create();
            $wasLive = $workflow->getVersion() > 0;

            $definition = Definition::fromJson($this->getDefinition($data));

            $workflow->setName((string) ($data['name'] ?? ''));
            $workflow->setStatus((int) ($data['status'] ?? WorkflowInterface::STATUS_DISABLED));
            $workflow->setTriggerType((string) ($data['trigger_type'] ?? WorkflowInterface::TRIGGER_TYPE_EVENT));
            $workflow->setTriggerRef((string) ($data['trigger_ref'] ?? ''));
            $workflow->setEntityType((string) ($data['entity_type'] ?? ''));
            $workflow->setConditionsSerialized(
                isset($data['conditions_serialized']) && $data['conditions_serialized'] !== ''
                    ? (string) $data['conditions_serialized']
                    : null
            );
            $workflow->setDefinition($definition->toJson());
            $workflow->setFanOut($this->resolveFanOut($data));
            $workflow->setLoopGuardDepth((int) ($data['loop_guard_depth'] ?? 1));
            $workflow->setWebsiteIds(
                isset($data['website_ids']) ? array_map('intval', (array) $data['website_ids']) : []
            );

            $this->workflowRepository->save($workflow);
            $this->dataPersistor->clear(self::PERSISTOR_KEY);
            $this->messageManager->addSuccessMessage(__('The workflow has been saved.'));
            $this->settleDraft((int) $workflow->getWorkflowId(), $wasLive);
            $this->surfaceValidationWarnings();

            return $this->getRequest()->getParam('back')
                ? $resultRedirect->setPath(
                    'mageos_workflows/workflow/edit',
                    ['workflow_id' => (int) $workflow->getWorkflowId()]
                )
                : $resultRedirect->setPath('mageos_workflows/workflow/index');
        } catch (NoSuchEntityException $e) {
            // The record being edited was deleted meanwhile: keep the merchant's input and
            // reopen it as a new workflow instead of dropping everything on the grid page.
            unset($data['workflow_id']);
            $this->dataPersistor->set(self::PERSISTOR_KEY, $data);
            $this->messageManager->addErrorMessage(
                __('This workflow no longer exists. Your input has been kept below; saving will create a new workflow.')
            );
            return $resultRedirect->setPath('mageos_workflows/workflow/edit');
        } catch (\InvalidArgumentException|AuthorizationException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (LocalizedException $e) {
            // Validation pipeline errors (ValidatorException et al.) carry actionable text
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Exception $e) {
            $this->logger->critical($e);
            $this->messageManager->addErrorMessage(__('Something went wrong while saving the workflow.'));
        }

        // Any failure path: persist the full posted data so the edit form restores it.
        $this->dataPersistor->set(self::PERSISTOR_KEY, $data);

        return $resultRedirect->setPath(
            'mageos_workflows/workflow/edit',
            $workflowId ? ['workflow_id' => $workflowId] : []
        );
    }

    /**
     * This form saves the live workflow. For one that was never live it showed
     * the draft, which is done now. Any other draft stays and is mentioned.
     */
    private function settleDraft(int $workflowId, bool $wasLive): void
    {
        if (!$this->lifecycle->hasDraft($workflowId)) {
            return;
        }
        if (!$wasLive) {
            $this->lifecycle->discardDraft($workflowId);
            return;
        }
        $this->messageManager->addWarningMessage(__(
            'This workflow also has changes that aren\'t live yet. They replace what you just saved '
            . 'when someone applies them. Open the visual editor to check or discard them.'
        ));
    }

    /**
     * Non-blocking findings from the validation pipeline (unreachable steps,
     * post-delay stale branches, …) surface as form warnings after a
     * successful save.
     */
    private function surfaceValidationWarnings(): void
    {
        $result = $this->validationResultRegistry->get();
        if ($result === null) {
            return;
        }
        foreach ($result->getWarnings() as $warning) {
            $this->messageManager->addWarningMessage($warning->getMessage());
        }
    }

    /**
     * Assemble the fan_out column JSON ({relation, cap}) from the two form
     * fields; null when no relation is chosen (today's per-entity behavior).
     * A blank cap defers to the global ceiling — omitted rather than stored 0.
     *
     * @param array<string, mixed> $data
     */
    private function resolveFanOut(array $data): ?string
    {
        $relation = trim((string) ($data['fan_out_relation'] ?? ''));
        if ($relation === '') {
            return null;
        }
        $config = ['relation' => $relation];
        $cap = $data['fan_out_cap'] ?? '';
        if (is_numeric($cap) && (int) $cap > 0) {
            $config['cap'] = (int) $cap;
        }
        return (string) json_encode($config, JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function getDefinition(array $data): string
    {
        $definition = $data['definition'] ?? '';

        return is_string($definition) && trim($definition) !== '' ? $definition : (string) json_encode(
            ['schema' => Definition::SCHEMA_VERSION, 'steps' => [], 'entry' => null],
            JSON_THROW_ON_ERROR
        );
    }
}
