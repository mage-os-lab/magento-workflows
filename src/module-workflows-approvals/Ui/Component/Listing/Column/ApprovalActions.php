<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Ui\Component\Listing\Column;

use Magento\Framework\Escaper;
use Magento\Framework\Phrase;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Execution\RunDefinitions;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Model\Decider;
use MageOS\WorkflowsApprovals\Model\DecisionEffects;
use MageOS\WorkflowsApprovals\Model\NoteFields;

/**
 * Decide right in the list, after a question that says what will happen
 */
class ApprovalActions extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly UrlInterface $urlBuilder,
        private readonly Decider $decider,
        private readonly DecisionEffects $effects,
        private readonly RunDefinitions $runDefinitions,
        private readonly NoteFields $noteFields,
        private readonly Escaper $escaper,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @inheritDoc
     *
     * @param array<string, mixed> $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        $items = $dataSource['data']['items'] ?? [];
        $open = array_filter($items, fn (array $item): bool => $item['status'] === ApprovalInterface::STATUS_OPEN
            && $this->decider->mayDecide(
                $item['required_role'],
                $item['assignee_user'],
                (int) $item['assignee_user_id']
            ));
        $definitions = $this->runDefinitions->get(array_map(intval(...), array_column($open, 'execution_id')));
        foreach ($items as $key => $item) {
            $url = $this->urlBuilder->getUrl('mageos_workflows_approvals/approval/view', ['uuid' => $item['uuid']]);
            $dataSource['data']['items'][$key]['decision_url'] = $url;
            $definition = isset($open[$key]) ? $definitions[(int) $item['execution_id']] ?? null : null;
            $dataSource['data']['items'][$key][$this->getData('name')] = [
                'view' => ['href' => $url, 'label' => isset($open[$key]) ? __('Decide') : __('View')],
            ] + ($definition === null ? [] : $this->getDecisions($item, $definition));
        }
        return $dataSource;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, array<string, mixed>>
     */
    private function getDecisions(array $item, Definition $definition): array
    {
        $stepKey = (string) $item['step_key'];
        $actions = [];
        if (!$this->asksForValues($definition, $stepKey)) {
            $actions['approve'] = $this->getDecision(
                $item,
                $definition,
                DecisionEffects::APPROVED,
                __('Approve'),
                __('If you approve: %1.', $this->effects->get($definition, $stepKey, DecisionEffects::APPROVED))
            );
        }
        $actions['reject'] = $this->getDecision(
            $item,
            $definition,
            DecisionEffects::REJECTED,
            __('Reject'),
            __('If you reject: %1.', $this->effects->get($definition, $stepKey, DecisionEffects::REJECTED))
        );
        return $actions;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function getDecision(
        array $item,
        Definition $definition,
        string $way,
        Phrase $label,
        Phrase $effect
    ): array {
        $isApproval = $way === DecisionEffects::APPROVED;
        $fields = $this->noteFields->get($definition, (string) $item['step_key'], (string) $item['entity_type'], $way);

        return [
            'href' => $this->urlBuilder->getUrl(
                'mageos_workflows_approvals/approval/decide',
                [
                    'uuid' => $item['uuid'],
                    'decision' => $isApproval ? ApprovalInterface::STATUS_APPROVED : ApprovalInterface::STATUS_REJECTED,
                ]
            ),
            'label' => $label,
            'confirm' => [
                // The question comes with values of the record. It is shown as HTML, and the list runs "${...}"
                'title' => $this->escaper->escapeHtml($item['title']),
                'message' => $this->escaper->escapeHtml($effect),
                'yes' => $label,
                'fields' => array_map(static fn (array $field): array => [
                    'required' => $field['isNeededToReject'] ? __('Say why you reject this.') : '',
                ] + $field, $fields),
                '__disableTmpl' => true,
            ],
            'post' => true,
        ];
    }

    /**
     * Values that an approval can't do without need the form
     */
    private function asksForValues(Definition $definition, string $stepKey): bool
    {
        $fields = $definition->hasStep($stepKey) ? $definition->getStep($stepKey)['config']['payload_fields'] ?? [] : [];

        return in_array(true, array_column(is_array($fields) ? $fields : [], 'required'), true);
    }
}
