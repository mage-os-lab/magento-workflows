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
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Lookup\TriggerRecordsPool;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use MageOS\WorkflowsAdminUi\Model\Editor\ScenarioInput;
use MageOS\WorkflowsAdminUi\Model\ResourceModel\TestLibrary;
use Psr\Log\LoggerInterface;

/**
 * Reuse a real record and edits to its inputs. This endpoint cannot save
 * workflows, generate cases or execute anything.
 */
class SavedTests extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::dry_run';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly WorkflowRepositoryInterface $workflows,
        private readonly WorkflowLifecycle $lifecycle,
        private readonly TestLibrary $library,
        private readonly RecordAccess $access,
        private readonly EntityLookupPool $lookup,
        private readonly TriggerRecordsPool $records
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
        if (!$user || !$this->_authorization->isAllowed('MageOS_Workflows::view')
            || !$this->_authorization->isAllowed('MageOS_Workflows::manage')
        ) {
            throw new AuthorizationException(__('You don’t have permission to use saved tests.'));
        }
        $workflow = $this->getWorkflowId();
        $fields = $this->lifecycle->getEditableFields($this->workflows->getById($workflow));
        $entity = $fields['entity_type'];
        $this->access->assertAllowed($entity);
        $event = $fields['trigger_type'] === WorkflowInterface::TRIGGER_TYPE_EVENT ? $fields['trigger_ref'] : '';
        if (!$this->records->mayReadEvent($event) || !$this->lookup->has($entity)) {
            throw new AuthorizationException(__('Saved tests are unavailable for this event.'));
        }
        $scope = [$entity, $fields['trigger_type'], $fields['trigger_ref']];
        if ($scope !== [
            $this->getStringParam('entity_type'), $this->getStringParam('trigger_type'),
            $this->getStringParam('trigger_ref') ?? '',
        ]) {
            throw new LocalizedException(__('Save the new start of this workflow before using saved tests.'));
        }

        $id = (int) $this->getIntParam('test_id');
        $operation = $this->getStringParam('operation');
        if ($operation === 'save') {
            $input = (string) $this->getStringParam('input');
            $data = strlen($input) <= 16384 ? json_decode($input, true, 8) : null;
            $case = is_array($data) ? ScenarioInput::read($data) : null;
            if ($case === null) {
                throw new LocalizedException(__('Check the name and test values. Omit IDs, passwords and keys.'));
            }
            $labels = $this->lookup->getLabels($entity, [$case['record']]);
            if (!isset($labels[$case['record']])) {
                throw new LocalizedException(__('Choose a record that is still available.'));
            }
            $id = $this->library->save($user, $workflow, $id, ['scope' => $scope] + $case);
        } elseif ($operation === 'delete' && $id > 0) {
            $this->library->delete($user, $workflow, $id);
            $id = 0;
        } elseif ($operation !== 'list') {
            throw new LocalizedException(__('Choose whether to list, save or delete a test.'));
        }

        $tests = $this->library->all($user, $workflow);
        $matching = array_filter($tests, static fn (array $test) => ($test['scope'] ?? null) === $scope);
        $labels = $this->lookup->getLabels($entity, array_column($matching, 'record'));
        $items = [];
        foreach ($tests as $key => $test) {
            $label = isset($matching[$key]) ? ($labels[$test['record']] ?? null) : null;
            $items[] = ['id' => $key] + ($label === null ? [] : [
                'name' => $test['name'],
                'record' => ['id' => $test['record'], 'label' => $label],
                'values' => (object) $test['values'],
                'cases' => $test['cases'],
            ]);
        }
        return ['id' => $id, 'items' => $items];
    }
}
