<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsMago\Model;

use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\ResourceModel\WorkflowDraft;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;

/**
 * Only an explicit request for one workflow needs its definition.
 */
class Overview
{
    public function __construct(
        private readonly WorkflowRepositoryInterface $workflows,
        private readonly WorkflowDraft $drafts,
        private readonly Outline $outline,
        private readonly EditorUrl $editor
    ) {
    }

    /**
     * Version zero is a shell for the draft, never the rule the merchant authored.
     *
     * @return array<string, mixed>
     */
    public function explain(int $id): array
    {
        try {
            $workflow = $this->workflows->getById($id);
        } catch (NoSuchEntityException) {
            return ['error' => 'No workflow with that ID was found. Use find to look up its name.'];
        }

        $draft = $this->drafts->get($id)['settings'] ?? null;
        $version = $workflow->getVersion();
        $url = $this->editor->get($id);
        $result = [
            'workflow_id' => $id,
            'name' => $workflow->getName(),
            'state' => Catalog::state($workflow->getStatus()),
            'version' => $version,
            'has_draft' => $draft !== null,
        ] + ($url === '' ? [] : ['admin_url' => $url]);

        if ($version > 0) {
            $result['published_summary'] = $this->outline->describe(
                $workflow->getTriggerType(),
                $workflow->getTriggerRef(),
                $workflow->getConditionsSerialized(),
                $workflow->getDefinition(),
                (bool) $workflow->getFanOut(),
                (bool) $workflow->getAggregation()
            );
        }
        if ($draft !== null) {
            $result['draft_summary'] = $this->outline->describe(
                (string) ($draft['trigger_type'] ?? ''),
                (string) ($draft['trigger_ref'] ?? ''),
                $draft['conditions_serialized'] ?? null,
                (string) ($draft['definition'] ?? ''),
                !empty($draft['fan_out_relation']),
                (bool) $workflow->getAggregation()
            );
        }
        if ($version === 0 && $draft === null) {
            $result['next_step'] = 'No steps have been saved yet. Open the workflow to see its starting point.';
        }
        return $result;
    }
}
