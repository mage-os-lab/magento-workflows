<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Connection;

use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\ConfigForm;
use MageOS\Workflows\Model\ResourceModel\WorkflowDraft;

/**
 * Which workflows use a key or account, live or in a draft.
 */
class ConnectionUsage
{
    private const SECRET = '/\bsecrets\.([A-Za-z0-9_\-]+(?:\.[A-Za-z0-9_\-]+)*)/';

    /** @var array<string, array<int, array<string, mixed>>> by action */
    private array $forms = [];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly ActionPool $actionPool
    ) {
    }

    /**
     * @return array<int, array{workflow_id: int, name: string, enabled: bool}>
     */
    public function getWorkflowsUsing(string $name): array
    {
        return $this->getAll()[mb_strtolower($name)] ?? [];
    }

    /**
     * @return array<string, array<int, array{workflow_id: int, name: string, enabled: bool}>> by lower-case name
     */
    public function getAll(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(
                    ['workflow' => $this->resourceConnection->getTableName('mageos_workflow')],
                    ['workflow_id', 'name', 'status', 'definition']
                )
                ->joinLeft(
                    ['draft' => $this->resourceConnection->getTableName(WorkflowDraft::TABLE)],
                    'draft.workflow_id = workflow.workflow_id',
                    ['settings']
                )
                ->order('workflow.name')
        );
        $usage = [];
        foreach ($rows as $row) {
            $draft = json_decode((string) $row['settings'], true);
            $names = array_merge(
                $this->getNamesIn((string) $row['definition']),
                $this->getNamesIn((string) ($draft['definition'] ?? ''))
            );
            foreach (array_unique(array_map('mb_strtolower', $names)) as $name) {
                $usage[$name][] = [
                    'workflow_id' => (int) $row['workflow_id'],
                    'name' => (string) ($draft['name'] ?? $row['name']),
                    'enabled' => (int) $row['status'] === WorkflowInterface::STATUS_ENABLED,
                ];
            }
        }
        return $usage;
    }

    /**
     * @return string[] names of the keys and accounts in a definition
     */
    public function getNamesIn(string $definitionJson): array
    {
        preg_match_all(self::SECRET, $definitionJson, $matches);
        $names = $matches[1];
        $definition = json_decode($definitionJson, true);
        $source = $definition['trigger_config']['connection'] ?? null;
        if (is_string($source) && $source !== '') {
            $names[] = $source;
        }
        $steps = $definition['steps'] ?? [];
        foreach (is_array($steps) ? $steps : [] as $step) {
            $step = (array) $step;
            $code = $step['action'] ?? null;
            if (is_string($code) && !$this->actionPool->has($code)) {
                // Its package is switched off, so any setting could name an account
                foreach ((array) ($step['config'] ?? []) as $value) {
                    if (is_string($value) && str_contains($value, '/')) {
                        $names[] = ConnectionStore::nameIn($value);
                    }
                }
            }
            foreach ($this->getConnectionSettings($step) as $setting) {
                $names[] = ConnectionStore::nameIn($setting['value']);
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * The settings of a step that name a key or account
     *
     * @param array<string, mixed> $step
     * @return array<int, array{type: string, value: string, field: string}>
     */
    public function getConnectionSettings(array $step): array
    {
        $form = $this->getForm($step['action'] ?? null);
        $config = (array) ($step['config'] ?? []) + array_column($form, 'default', 'name');
        $settings = [];
        foreach ($form as $field) {
            $type = $field['connection']
                ?? (($field['type'] ?? '') === 'secret' && ($field['stores'] ?? '') === 'name'
                    ? Connection::TYPE_KEY
                    : null);
            $value = $config[$field['name'] ?? ''] ?? null;
            if ($type !== null && is_string($value) && $value !== '' && ConfigForm::isShown($field, $config)) {
                $settings[] = ['type' => (string) $type, 'value' => $value, 'field' => (string) $field['name']];
            }
        }
        return $settings;
    }

    /**
     * Forms can ask the database, and the page with all connections looks at every step of every workflow
     *
     * @return array<int, array<string, mixed>>
     */
    private function getForm(mixed $code): array
    {
        if (!is_string($code)) {
            return [];
        }
        if (!isset($this->forms[$code])) {
            $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;
            $this->forms[$code] = $action instanceof ActionMetadataInterface ? $action->getConfigForm() : [];
        }
        return $this->forms[$code];
    }
}
