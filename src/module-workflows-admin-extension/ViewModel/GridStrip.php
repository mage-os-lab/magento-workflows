<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\ViewModel;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\EntityTypeMetadataProviderInterface;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\WorkflowsAdminExtension\Model\WorkflowCountProvider;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;
use MageOS\WorkflowsAdminUi\Model\Execution\RunState;

/**
 * The line above the orders, customers and products: how many workflows are on for them, and
 * how many wait for a decision.
 *
 * Other modules add the line to a list of theirs with a layout file like sales_order_index.xml.
 */
class GridStrip implements ArgumentInterface
{
    private const ACL_VIEW = 'MageOS_Workflows::view';
    private const ACL_MANAGE = 'MageOS_Workflows::manage';
    private const CONFIG_EXPOSE = 'mageos_workflows/general/expose_on_entity_grids';

    /** @var array<string, array{enabled:int, total:int}> per-request count memo */
    private array $countsByEntityType = [];

    public function __construct(
        private readonly WorkflowCountProvider $countProvider,
        private readonly EntityTypeMetadataProviderInterface $entityTypeMetadata,
        private readonly AuthorizationInterface $authorization,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly UrlInterface $urlBuilder,
        private readonly EditorUrl $editorUrl,
        private readonly ResourceConnection $resourceConnection,
        private readonly PauseSwitch $pauseSwitch
    ) {
    }

    /**
     * Renders nothing when the toggle is off, the admin lacks view access, or
     * there is nothing to show (no workflows and no ability to create one).
     */
    public function shouldRender(string $entityType): bool
    {
        if (!$this->scopeConfig->isSetFlag(self::CONFIG_EXPOSE)) {
            return false;
        }
        if (!$this->authorization->isAllowed(self::ACL_VIEW)) {
            return false;
        }
        if ($this->getTotalCount($entityType) === 0 && !$this->canManage()) {
            return false;
        }
        return true;
    }

    public function canManage(): bool
    {
        return $this->authorization->isAllowed(self::ACL_MANAGE);
    }

    public function getEnabledCount(string $entityType): int
    {
        return $this->counts($entityType)['enabled'];
    }

    public function getTotalCount(string $entityType): int
    {
        return $this->counts($entityType)['total'];
    }

    /**
     * How many workflows are on, as a sentence, or that they are paused
     */
    public function getSummary(string $entityType): string
    {
        $records = $this->getRecordName($entityType);
        if ($this->getEnabledCount($entityType) > 0 && $this->pauseSwitch->isPaused()) {
            return (string) __('All workflows are paused');
        }

        return (string) match ($this->getEnabledCount($entityType)) {
            0 => __('No workflow is on for %1', $records),
            1 => __('1 workflow is on for %1', $records),
            default => __('%1 workflows are on for %2', $this->getEnabledCount($entityType), $records),
        };
    }

    /**
     * "orders", within a sentence
     */
    private function getRecordName(string $entityType): string
    {
        foreach ($this->entityTypeMetadata->getEntityTypes() as $metadata) {
            if ($metadata->getCode() === $entityType) {
                $label = $metadata->getLabel();
                break;
            }
        }
        return (string) match ($entityType) {
            'sales_order' => __('orders'),
            'customer' => __('customers'),
            'catalog_product' => __('products'),
            default => '"' . ($label ?? $entityType) . '"',
        };
    }

    /**
     * The workflows that are on for this kind of record, or all of them if none is
     */
    public function getViewUrl(string $entityType): string
    {
        $filters = ['entity_type' => [$entityType]];
        if ($this->getEnabledCount($entityType) > 0) {
            $filters['status'] = [WorkflowInterface::STATUS_ENABLED];
        }
        return $this->urlBuilder->getUrl('mageos_workflows/workflow/index', ['_query' => ['filters' => $filters]]);
    }

    /**
     * How many runs wait until somebody decides about a record of this kind, as a sentence. Empty if none does.
     */
    public function getDecisions(string $entityType): string
    {
        $count = $this->countDecisions($entityType);

        return (string) match ($count) {
            0 => '',
            1 => __('1 waits for a decision'),
            default => __('%1 wait for a decision', $count),
        };
    }

    private function countDecisions(string $entityType): int
    {
        $connection = $this->resourceConnection->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('mageos_workflow_execution'),
                    [new Expression('COUNT(*)')]
                )
                ->where('waiting_for = ?', WorkflowExecutionInterface::WAITING_FOR_APPROVAL)
                ->where('status = ?', WorkflowExecutionInterface::STATUS_WAITING)
                ->where('mode = ?', WorkflowExecutionInterface::MODE_LIVE)
                ->where('entity_type = ?', $entityType)
        );
    }

    public function getDecisionsUrl(string $entityType): string
    {
        return $this->urlBuilder->getUrl('mageos_workflows/execution/index', ['_query' => ['filters' => [
            'status' => [RunState::DECISION],
            'entity_type' => [$entityType],
        ]]]);
    }

    /**
     * A new workflow for this kind of record
     */
    public function getCreateUrl(string $entityType): string
    {
        return $this->editorUrl->get(null, $entityType);
    }

    /**
     * @return array{enabled:int, total:int}
     */
    private function counts(string $entityType): array
    {
        return $this->countsByEntityType[$entityType]
            ??= $this->countProvider->getCounts($entityType);
    }
}
