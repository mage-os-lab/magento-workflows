<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\User\Model\User;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Trigger\TriggerAvailability;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use MageOS\WorkflowsAdminUi\Model\Editor\RecordingConfig;
use Psr\Log\LoggerInterface;

/** Wait for the next matching delivery. Never test or run a workflow implicitly. */
class RecordEvent extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::dry_run';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly WorkflowRepositoryInterface $workflows,
        private readonly WorkflowLifecycle $lifecycle,
        private readonly RecordingConfig $config,
        private readonly TriggerAvailability $availability,
        private readonly EntityLookupPool $lookup
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array|Json
    {
        $identity = $this->_auth->getUser();
        $user = $identity instanceof User ? (int) $identity->getId() : 0;
        $this->releaseSession();
        $recorder = $this->availability->getRecorder();
        if (!$user || !$this->config->allowed() || !$recorder) {
            throw new AuthorizationException(__('You don’t have permission to record this event.'));
        }

        $workflow = $this->getWorkflowId();
        $operation = $this->getStringParam('operation');
        $id = (string) $this->getStringParam('recording_id');
        if ($operation !== 'start' && !preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            throw new LocalizedException(__('Start a new recording.'));
        }
        if ($operation === 'cancel') {
            $recorder->cancel($user, $workflow, $id);
            return ['state' => 'stopped'];
        }

        $fields = $this->lifecycle->getEditableFields($this->workflows->getById($workflow));
        $entity = $fields['entity_type'];
        $event = $fields['trigger_ref'];
        $websites = array_map('intval', $fields['website_ids']);
        if ($fields['trigger_type'] !== WorkflowInterface::TRIGGER_TYPE_EVENT
            || $event !== $this->getStringParam('trigger_ref') || $entity !== $this->getStringParam('entity_type')
            || implode(',', $websites) !== (string) $this->getStringParam('websites')
        ) {
            throw new LocalizedException(__('Save the start and websites of this workflow before recording.'));
        }
        if (!$this->config->supports($entity, $event)) {
            throw new AuthorizationException(__('Recording isn’t available for this event.'));
        }
        if ($operation === 'start') {
            return ['state' => 'waiting'] + $recorder->start($user, $workflow, $event, $websites);
        }
        if ($operation !== 'check') {
            throw new LocalizedException(__('Choose whether to start, check or stop a recording.'));
        }
        $sample = $recorder->take($user, $workflow, $event, $websites, $id);
        if (!$sample) {
            return ['state' => $sample === null ? 'stopped' : 'waiting'];
        }
        $record = $sample['record'];
        $label = $this->lookup->getLabels($entity, [$record])[$record] ?? null;
        if ($label === null) {
            throw new LocalizedException(__('This record is no longer available. Try recording another event.'));
        }
        return [
            'state' => 'ready',
            'record' => ['id' => $record, 'label' => $label],
            'values' => (object) $sample['values'],
        ];
    }
}
