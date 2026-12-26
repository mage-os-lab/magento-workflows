<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Import;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Import\WorkflowImporter;
use MageOS\Workflows\Model\Lifecycle\WorkflowHistory;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;

/**
 * Makes a workflow from a file. It becomes a draft, so the editor can show what is missing
 * in this shop, like an extension or a discount.
 */
class FileImport
{
    public function __construct(
        private readonly WorkflowLifecycle $lifecycle,
        private readonly WorkflowHistory $history,
        private readonly ShopCheck $shopCheck,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array{workflow_id: int, points: string[]} what to look at before it is turned on
     * @throws LocalizedException when the text isn't an exported workflow
     */
    public function import(string $json): array
    {
        $export = json_decode($json, true);
        if (!is_array($export) || !$this->isWorkflow($export)) {
            throw new LocalizedException(
                __('This file is not a workflow. Choose one that was saved with "Save as file".')
            );
        }
        ['definition' => $export['definition'], 'points' => $points] = $this->shopCheck->check($export['definition']);
        $workflowId = $this->lifecycle->create(
            $this->toFields($export),
            is_array($export['aggregation'] ?? null) ? (string) json_encode($export['aggregation']) : null
        );
        $this->history->add($workflowId, WorkflowHistory::IMPORTED);

        return ['workflow_id' => $workflowId, 'points' => $points];
    }

    /**
     * Steps may be unfinished, the editor says what is missing. But they have to be steps.
     *
     * @param array<string, mixed> $export
     */
    private function isWorkflow(array $export): bool
    {
        $steps = $export['definition']['steps'] ?? null;

        return ($export['format'] ?? null) === WorkflowImporter::FORMAT
            && is_array($steps)
            && array_filter($steps, static fn (mixed $step): bool => !is_string($step['type'] ?? null)) === [];
    }

    /**
     * @param array<string, mixed> $export
     * @return array<string, mixed>
     */
    private function toFields(array $export): array
    {
        $name = is_string($export['name'] ?? null) ? trim($export['name']) : '';

        return [
            'name' => $this->getFreeName($name !== '' ? $name : (string) __('Workflow from a file')),
            'definition' => (string) json_encode($export['definition'], JSON_UNESCAPED_SLASHES),
            'fan_out_relation' => $export['fan_out']['relation'] ?? '',
            'fan_out_cap' => $export['fan_out']['cap'] ?? '',
        ] + array_filter(array_intersect_key($export, array_flip([
            'trigger_type',
            'trigger_ref',
            'entity_type',
            'conditions_serialized',
            'loop_guard_depth',
        ])), 'is_scalar');
    }

    /**
     * "Reviews (2)" when there is a workflow "Reviews"
     */
    private function getFreeName(string $name): string
    {
        $first = (string) preg_replace('/ \(\d+\)$/', '', $name);
        $connection = $this->resourceConnection->getConnection();
        $names = array_map('mb_strtolower', $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName('mageos_workflow'), 'name')
                ->where('name LIKE ?', addcslashes($first, '\\%_') . '%')
        ));
        $free = $name;
        for ($number = 2; in_array(mb_strtolower($free), $names, true); $number++) {
            $free = $first . ' (' . $number . ')';
        }
        return $free;
    }
}
