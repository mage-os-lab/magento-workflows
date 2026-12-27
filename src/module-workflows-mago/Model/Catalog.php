<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Model;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface as Run;
use MageOS\Workflows\Api\Data\WorkflowInterface as Workflow;
use MageOS\Workflows\Model\Template\CompatibilityChecker;
use MageOS\Workflows\Model\Template\TemplateSourceInterface;
use MageOS\Workflows\Model\Template\TemplateWords;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;

/**
 * Bounded lists for chat. Never load workflow definitions, run context, error messages or a template's answers.
 */
class Catalog
{
    private const LIMIT = 8;
    public const STATES = [
        'on' => Workflow::STATUS_ENABLED,
        'off' => Workflow::STATUS_DISABLED,
        'trial' => Workflow::STATUS_SHADOW,
        'suspended' => Workflow::STATUS_SUSPENDED,
    ];

    /**
     * @param ResourceConnection $resource
     * @param EditorUrl $editor
     * @param UrlInterface $url
     * @param TemplateSourceInterface $templates
     * @param CompatibilityChecker $compatibility
     * @param TemplateWords $words
     * @param ResolverInterface $locale
     * @param TimezoneInterface $timezone
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EditorUrl $editor,
        private readonly UrlInterface $url,
        private readonly TemplateSourceInterface $templates,
        private readonly CompatibilityChecker $compatibility,
        private readonly TemplateWords $words,
        private readonly ResolverInterface $locale,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * Find an exact workflow ID or a literal substring of a name.
     *
     * @param int|null $id
     * @param string $query
     * @param string|null $state
     * @return array<string, mixed>
     */
    public function find(?int $id, string $query, ?string $state = null): array
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from(
            ['w' => $this->resource->getTableName('mageos_workflow')],
            ['workflow_id', 'name', 'status', 'trigger_type', 'version']
        )->joinLeft(
            ['d' => $this->resource->getTableName('mageos_workflow_draft')],
            'd.workflow_id = w.workflow_id',
            ['draft_id' => 'workflow_id']
        );
        if ($id !== null) {
            $select->where('w.workflow_id = ?', $id);
        } elseif ($query !== '') {
            $select->where('LOCATE(?, w.name) > 0', $query);
        }
        if ($state === 'draft') {
            $select->where('d.workflow_id IS NOT NULL');
        } elseif ($state !== null) {
            if (!isset(self::STATES[$state])) {
                return ['error' => 'Unknown workflow state.'];
            }
            $select->where('w.status = ?', self::STATES[$state]);
        }
        $rows = $db->fetchAll($select->order('w.workflow_id DESC')->limit(self::LIMIT + 1));
        $items = [];
        foreach (array_slice($rows, 0, self::LIMIT) as $row) {
            $url = $this->editor->get((int) $row['workflow_id']);
            $items[] = [
                'workflow_id' => (int) $row['workflow_id'],
                'name' => (string) $row['name'],
                'state' => self::state((int) $row['status']),
                'version' => (int) $row['version'],
                'has_draft' => $row['draft_id'] !== null,
                'start' => (string) $row['trigger_type'],
            ] + ($url === '' ? [] : ['admin_url' => $url]);
        }
        return $this->result($items, count($rows), 'mageos_workflows/workflow/index');
    }

    /**
     * A link only. The editor checks record access and asks before generating or running anything.
     *
     * @return array<string, mixed>
     */
    public function testCases(int $id): array
    {
        if (!$this->editor->hasVisualEditor()) {
            return ['error' => 'Test cases require the visual workflow editor.'];
        }
        $workflow = $this->find($id, '')['items'][0] ?? null;
        if (empty($workflow['admin_url'])) {
            return ['error' => 'Find an existing workflow you can edit.'];
        }
        return [
            'items' => [['name' => $workflow['name'], 'admin_url' => $workflow['admin_url'] . '#test']],
            'more' => false,
        ];
    }

    /**
     * Keep activation separate from having unpublished changes.
     */
    public static function state(int $status): string
    {
        return array_search($status, self::STATES, true) ?: 'unknown';
    }

    /**
     * Find the latest runs without reading the data they worked on.
     *
     * @param int|null $id
     * @param string|null $status
     * @param string|null $period
     * @param string $mode
     * @param string $query
     * @return array<string, mixed>
     */
    public function runs(
        ?int $id,
        ?string $status,
        ?string $period = null,
        string $mode = Run::MODE_LIVE,
        string $query = ''
    ): array {
        $db = $this->resource->getConnection();
        $select = $db->select()->from(
            ['e' => $this->resource->getTableName('mageos_workflow_execution')],
            ['execution_id', 'workflow_id', 'status', 'mode', 'triggered_at']
        )->joinLeft(
            ['w' => $this->resource->getTableName('mageos_workflow')],
            'e.workflow_id = w.workflow_id',
            ['name']
        );
        if ($id !== null) {
            $select->where('e.workflow_id = ?', $id);
        }
        if ($status !== null) {
            $select->where('e.status = ?', $status);
        }
        if ($mode !== 'all') {
            $select->where('e.mode = ?', $mode);
        }
        $range = ['mode' => $mode];
        $zone = new \DateTimeZone($this->timezone->getConfigTimezone());
        $utc = new \DateTimeZone('UTC');
        if ($period !== null) {
            $bounds = RunPeriod::bounds($period, new \DateTimeImmutable('now', $zone));
            $select->where('e.triggered_at >= ?', $bounds['from'])->where('e.triggered_at < ?', $bounds['before']);
            $range['period'] = $bounds['label'];
        }
        if ($id === null && $query !== '') {
            // A name that never matches must not walk the entire execution history.
            $ids = $db->fetchCol($db->select()
                ->from($this->resource->getTableName('mageos_workflow'), ['workflow_id'])
                ->where('LOCATE(?, name) > 0', $query)
                ->limit(self::LIMIT + 1));
            if (!$ids) {
                return $range + $this->result([], 0, 'mageos_workflows/execution/index');
            }
            if (count($ids) > self::LIMIT) {
                return ['error' => 'Several workflows match. Use find and ask for a more specific name or ID.'];
            }
            $select->where('e.workflow_id IN (?)', $ids);
        }
        $rows = $db->fetchAll($select->order('e.execution_id DESC')->limit(self::LIMIT + 1));
        $items = [];
        foreach (array_slice($rows, 0, self::LIMIT) as $row) {
            $start = new \DateTimeImmutable((string) $row['triggered_at'], $utc);
            $items[] = [
                'run_id' => (int) $row['execution_id'],
                'workflow_id' => (int) $row['workflow_id'],
                'name' => (string) $row['name'],
                'status' => (string) $row['status'],
                'mode' => (string) $row['mode'],
                'started_local' => $start->setTimezone($zone)->format('Y-m-d H:i:s T'),
                'admin_url' => $this->url->getUrl('mageos_workflows/execution/view', [
                    'execution_id' => (int) $row['execution_id'],
                ]),
            ];
        }
        return $range + $this->result($items, count($rows), 'mageos_workflows/execution/index');
    }

    /**
     * Same compatibility check, search words and setup screens as the template gallery.
     *
     * @param string $query
     * @return array<string, mixed>
     */
    public function templates(string $query): array
    {
        $locale = (string) $this->locale->getLocale();
        $query = mb_strtolower($query);
        $terms = array_unique(preg_split('/[^\p{L}\p{N}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $matches = [];
        foreach ($this->templates->list() as $summary) {
            $title = $summary->getTitle($locale);
            $description = $summary->getDescription($locale);
            $heading = mb_strtolower($title);
            $text = mb_strtolower($description . ' ' . $this->words->get($summary));
            // An exact title should win over a more specialised variant with the same words.
            $rank = (int) ($query === $heading);
            foreach ($terms as $word) {
                $rank += str_contains($heading, $word) ? 3 : (int) str_contains($text, $word);
            }
            if (($terms === [] || $rank > 0) && $this->compatibility->check($summary, $locale)->isCompatible()) {
                $matches[] = [$rank, $summary->getCode(), $title, $description];
            }
        }
        usort($matches, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
        $items = [];
        foreach (array_slice($matches, 0, self::LIMIT) as [, $code, $title, $description]) {
            $items[] = [
                'template' => $title,
                'description' => $description,
                'admin_url' => $this->editor->getTemplate($code),
            ];
        }
        return $this->result($items, count($matches), 'mageos_workflows/template/index');
    }

    /**
     * Include the link to the full list if the merchant needs to search further.
     *
     * @param array<int,array<string,mixed>> $items
     * @param int $count
     * @param string $route
     * @return array<string, mixed>
     */
    private function result(array $items, int $count, string $route): array
    {
        return ['items' => $items, 'more' => $count > self::LIMIT]
            + ($items === [] || $count > self::LIMIT ? ['admin_url' => $this->url->getUrl($route)] : []);
    }
}
