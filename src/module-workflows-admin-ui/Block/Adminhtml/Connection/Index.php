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
        return $this->connectionStore->getList();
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
        $this->workflows ??= $this->usage->getAll();

        return array_map(
            fn (array $workflow): array => $workflow + ['url' => $this->editorUrl->get($workflow['workflow_id'])],
            $this->workflows[mb_strtolower($connection->name)] ?? []
        );
    }

    public function getRemovalWarning(Connection $connection): string
    {
        $names = array_column($this->getWorkflows($connection), 'name');

        return $names === [] ? '' : (string) __(
            'These workflows use "%1" and will fail without it: %2',
            $connection->name,
            implode(', ', $names)
        );
    }

    /**
     * A name nobody has to think about
     */
    public function suggestName(string $label): string
    {
        $base = trim((string) preg_replace('/[^\w\-]+/', '_', $label), '_');
        $name = $base;
        for ($number = 2; $this->connectionStore->get($name) !== null; $number++) {
            $name = $base . '_' . $number;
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
            'saveUrl' => $this->getUrl('mageos_workflows/connection/save'),
            'testUrl' => $this->getUrl('mageos_workflows/connection/test'),
            'deleteUrl' => $this->getUrl('mageos_workflows/connection/delete'),
        ]);
    }
}
