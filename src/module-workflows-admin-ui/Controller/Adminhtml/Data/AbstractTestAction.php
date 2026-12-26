<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\DryRun\DryRunRequest;
use MageOS\Workflows\Model\Lifecycle\WorkflowFields;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;

/**
 * Tries the posted workflow, saved or not, with a real record.
 *
 * POST definition, conditions_serialized, trigger_type, trigger_ref,
 * entity_type, entity_id, website_ids, payload (JSON object that replaces
 * trigger values)
 */
abstract class AbstractTestAction extends AbstractJsonAction
{
    /**
     * @param array<string, mixed> $fields the posted workflow, see WorkflowFields
     * @throws LocalizedException
     */
    protected function getTestRequest(array $fields): DryRunRequest
    {
        if ($fields['entity_type'] === '') {
            throw new LocalizedException(__('Choose what starts this workflow first.'));
        }
        $payload = json_decode($this->getStringParam('payload') ?? '{}', true);
        if (!is_array($payload)) {
            throw new LocalizedException(__('The values for this test could not be read.'));
        }
        unset($payload['entity_id']);

        return new DryRunRequest(
            $fields['definition'],
            $fields['conditions_serialized'] ?: null,
            $fields['entity_type'],
            $this->getIntParam('entity_id'),
            null,
            $this->getIntParam('workflow_id'),
            $fields['name'],
            WorkflowFields::fanOutJson($fields),
            $fields['trigger_type'],
            $fields['trigger_ref'],
            $payload,
            $fields['website_ids']
        );
    }
}
