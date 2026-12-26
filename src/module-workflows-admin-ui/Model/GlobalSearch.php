<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model;

use Magento\Backend\Model\Menu\Config as MenuConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DataObject;

/**
 * The pages of the menu and the workflows by name, for the search at the top of the admin. Magento
 * sets "query" and asks for "results".
 */
class GlobalSearch extends DataObject
{
    private const MENU = 'MageOS_Workflows::automation';
    private const MAIN_PAGES = [
        'MageOS_Workflows::workflow_index',
        'MageOS_Workflows::execution_index',
        'MageOS_Workflows::template_index',
    ];
    private const MIN_LENGTH = 3;
    private const MAX_WORKFLOWS = 5;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        private readonly MenuConfig $menuConfig,
        private readonly AuthorizationInterface $authorization,
        private readonly ResourceConnection $resourceConnection,
        private readonly EditorUrl $editorUrl,
        array $data = []
    ) {
        parent::__construct($data);
    }

    public function load(): self
    {
        $query = mb_strtolower(trim((string) $this->getData('query')));

        return $this->setData('results', mb_strlen($query) < self::MIN_LENGTH ? [] : [
            ...$this->findPages($query),
            ...$this->findWorkflows($query),
        ]);
    }

    /**
     * @return array<int, array{id: string, type: string, name: string, description: string, url: string}>
     */
    private function findPages(string $query): array
    {
        $menu = $this->menuConfig->getMenu()->get(self::MENU);
        if ($menu === null || !$menu->hasChildren()) {
            return [];
        }
        // What other systems call this
        $isSynonym = $this->matches(
            (string) __('workflows, automation, automatic, automate, rules, triggers'),
            $query
        );
        $pages = [];
        foreach ($menu->getChildren() as $item) {
            $title = (string) __($item->getTitle());
            $isFound = $this->matches($title, $query)
                || $isSynonym && in_array($item->getId(), self::MAIN_PAGES, true);
            if ($isFound && $item->isAllowed()) {
                $pages[] = [
                    'id' => 'mageos_workflows/page/' . $item->getId(),
                    'type' => (string) __('Page'),
                    'name' => $title,
                    'description' => (string) __('Marketing / %1', __($menu->getTitle())),
                    'url' => $item->getUrl(),
                ];
            }
        }
        return $pages;
    }

    /**
     * Whether one of the words, separated by commas, begins like this
     */
    private function matches(string $words, string $query): bool
    {
        return array_filter(
            explode(',', mb_strtolower($words)),
            static fn (string $word): bool => str_starts_with(trim($word), $query)
        ) !== [];
    }

    /**
     * @return array<int, array{id: string, type: string, name: string, description: string, url: string}>
     */
    private function findWorkflows(string $query): array
    {
        if (!$this->authorization->isAllowed('MageOS_Workflows::view')) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();

        return array_map(fn (array $row): array => [
            'id' => 'mageos_workflows/workflow/' . $row['workflow_id'],
            'type' => (string) __('Workflow'),
            'name' => (string) $row['name'],
            'description' => '',
            'url' => $this->editorUrl->get((int) $row['workflow_id']),
        ], $connection->fetchAll(
            $connection->select()
                ->from($this->resourceConnection->getTableName('mageos_workflow'), ['workflow_id', 'name'])
                ->where('name LIKE ?', '%' . addcslashes($query, '%_\\') . '%')
                ->order('name')
                ->limit(self::MAX_WORKFLOWS)
        ));
    }
}
