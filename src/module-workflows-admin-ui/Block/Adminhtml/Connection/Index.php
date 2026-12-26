<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml\Connection;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use MageOS\Workflows\Api\ConnectionTypeInterface;
use MageOS\Workflows\Model\Connection\Connection;
use MageOS\Workflows\Model\Connection\ConnectionManager;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Connection\ConnectionTypePool;
use MageOS\Workflows\Model\Connection\ConnectionUsage;
use MageOS\WorkflowsAdminUi\Model\AiSetup;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;

/**
 * Everything workflows sign in with, what it is for and who uses it.
 */
class Index extends Template
{
    /** @var Connection[]|null */
    private ?array $connections = null;

    /** @var array<string, true> */
    private array $names = [];

    /** @var array<int, string> */
    private array $editorUrls = [];

    /** @var array<string, array<int, array{workflow_id: int, name: string, enabled: bool}>>|null */
    private ?array $workflows = null;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly ConnectionStore $connectionStore,
        private readonly ConnectionTypePool $types,
        private readonly ConnectionUsage $usage,
        private readonly EditorUrl $editorUrl,
        private readonly AiSetup $aiSetup,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return Connection[]
     */
    public function getConnections(): array
    {
        if ($this->connections === null) {
            $this->connections = $this->connectionStore->getList();
            foreach ($this->connections as $connection) {
                $this->names[mb_strtolower($connection->name)] = true;
            }
        }
        return $this->connections;
    }

    /**
     * @return ConnectionTypeInterface[] code => service
     */
    public function getServices(): array
    {
        return $this->types->getAll();
    }

    public function getService(Connection $connection): ?ConnectionTypeInterface
    {
        return $this->types->get($connection->type);
    }

    public function getTypeLabel(Connection $connection): string
    {
        return $connection->type === Connection::TYPE_KEY
            ? (string) __('Password or key')
            : $this->getService($connection)?->getLabel() ?? $connection->type;
    }

    public function describe(Connection $connection): string
    {
        if ($connection->type === Connection::TYPE_KEY) {
            return '';
        }
        return $this->getService($connection)?->describe($connection->details)
            ?? (string) __('The module for this service is switched off. Its steps don\'t work.');
    }

    /**
     * @return array<int, array{name: string, enabled: bool, url: string}>
     */
    public function getWorkflows(Connection $connection): array
    {
        if (!$this->getAuthorization()->isAllowed('MageOS_Workflows::view')
            && !$this->getAuthorization()->isAllowed('MageOS_Workflows::manage')
        ) {
            return [];
        }

        $workflows = $this->getUsage($connection);
        foreach ($workflows as $index => $workflow) {
            $id = $workflow['workflow_id'];
            $workflows[$index]['url'] = $this->editorUrls[$id] ??= $this->editorUrl->get($id);
        }
        return $workflows;
    }

    /**
     * @return array<int, array{workflow_id: int, name: string, enabled: bool}>
     */
    private function getUsage(Connection $connection): array
    {
        $this->workflows ??= $this->usage->getAll();
        return $this->workflows[mb_strtolower($connection->name)] ?? [];
    }

    /**
     * Count both published and draft uses once per workflow.
     */
    public function getUsageCount(Connection $connection): int
    {
        return count($this->getUsage($connection));
    }

    public function getRemovalWarning(Connection $connection): string
    {
        return $this->getUsageCount($connection) === 0 ? '' : (string) __(
            'Steps that use "%1" will stop working. Replace the connection to keep them running.',
            $connection->name
        );
    }

    /**
     * A name nobody has to think about
     */
    public function suggestName(string $label): string
    {
        $this->getConnections();
        $limit = ConnectionManager::MAX_NAME_LENGTH;
        $base = trim(substr((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $label), 0, $limit), '_');
        $base = $base === '' ? 'Connection' : $base;
        $name = $base;
        for ($number = 2; isset($this->names[strtolower($name)]); $number++) {
            $suffix = '_' . $number;
            $name = substr($base, 0, $limit - strlen($suffix)) . $suffix;
        }
        return $name;
    }

    /**
     * Where to connect an AI provider, which has settings of its own. Empty when that is done or not allowed.
     */
    public function getAiSetupUrl(): string
    {
        return $this->aiSetup->isMissing() ? $this->aiSetup->getUrl() : '';
    }

    public function getSettingsJson(): string
    {
        return (string) json_encode([
            'maxFileBytes' => ConnectionManager::MAX_VALUE_BYTES,
            'saveUrl' => $this->getUrl('mageos_workflows/connection/save'),
            'testUrl' => $this->getUrl('mageos_workflows/connection/test'),
            'deleteUrl' => $this->getUrl('mageos_workflows/connection/delete'),
        ]);
    }
}
