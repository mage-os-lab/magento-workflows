<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGoogleSheets\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Connection\Connection;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Option\AbstractOptionSource;

/**
 * The tabs of the file whose link somebody pastes, as "<connection>/<file ID>/<tab ID>".
 * All IDs stay the same when a file or a tab gets another name.
 */
class SheetOptionSource extends AbstractOptionSource
{
    private const LINK = '#^https?://docs\.google\.com/spreadsheets/(?:u/\d+/)?d/([\w\-]{20,})(?:/|\?|\#|$)#';
    private const LABELS = 'mageos_workflows_google_sheets';
    private const CACHE_SECONDS = 2592000;
    private const MAX_LABELS = 500;
    private const SHOWN_COLUMNS = 6;

    public function __construct(
        private readonly SheetsApi $api,
        private readonly ConnectionStore $connectionStore,
        private readonly CacheInterface $cache
    ) {
    }

    public function getCode(): string
    {
        return 'google_sheet_tabs';
    }

    /**
     * An entry without a value is a hint, choosing it chooses nothing
     *
     * @inheritDoc
     */
    public function fetch(?string $query = null): array
    {
        $query = trim((string) $query);
        $connections = $this->connectionStore->getList(SheetsConnection::CODE);
        if ($connections === []) {
            return self::askToConnect();
        }
        $setting = self::parse($query);
        $file = $setting['file'] ?? (preg_match(self::LINK, $query, $matches) ? $matches[1] : null);
        if ($setting !== null) {
            $connections = array_intersect_key($connections, [$setting['connection'] => true]);
        } elseif ($file === null) {
            $known = self::filter($this->loadOptions(), $query, self::RESULT_LIMIT);
            return str_starts_with($query, 'http')
                ? self::hint(__('This is not the link of a Google Sheet. Copy it from the address bar.'))
                : ($known ?: self::hint(__('Paste the link of a Google Sheet here.')));
        }
        $problem = null;
        foreach ($connections as $connection) {
            try {
                return $this->toOptions($connection, (string) $file);
            } catch (LocalizedException $e) {
                // Another account may be allowed to open it
                $problem ??= $e;
            }
        }
        if ($setting !== null) {
            // A step shows its setting, also while Google can't be asked
            return self::filter($this->loadOptions(), $query, 1);
        }
        return $problem === null ? [] : self::hint($problem->getMessage());
    }

    public function hasValue(string $value): bool
    {
        return in_array($value, array_column($this->fetch($value), 'value'), true);
    }

    /**
     * @return array{connection: string, file: string, tab: int}|null
     */
    public static function parse(string $setting): ?array
    {
        return preg_match('#^([^/:]+)/([\w\-]{20,})/(\d+)$#', $setting, $matches)
            ? ['connection' => $matches[1], 'file' => $matches[2], 'tab' => (int) $matches[3]]
            : null;
    }

    /**
     * What was looked up before, without asking Google
     *
     * @inheritDoc
     */
    protected function loadOptions(): array
    {
        $connections = $this->connectionStore->getList(SheetsConnection::CODE);
        $options = [];
        foreach ((array) json_decode((string) $this->cache->load(self::LABELS), true) as $value => $label) {
            if (isset($connections[ConnectionStore::nameIn((string) $value)])) {
                $options[] = ['value' => (string) $value, 'label' => (string) $label];
            }
        }
        return $options;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     * @throws LocalizedException
     */
    private function toOptions(Connection $connection, string $fileId): array
    {
        $file = $this->api->getFile(
            ServiceAccount::fromJson((string) $this->connectionStore->getValue($connection->name, $connection->type)),
            $fileId
        );
        $options = [];
        foreach ($file['tabs'] as $tabId => $tab) {
            $columns = array_filter($tab['columns'], static fn (string $name): bool => trim($name) !== '');
            $names = implode(', ', array_slice($columns, 0, self::SHOWN_COLUMNS))
                . (count($columns) > self::SHOWN_COLUMNS ? ', …' : '');
            $options[] = [
                'value' => $connection->name . '/' . $fileId . '/' . $tabId,
                'label' => $file['title'] . ' > ' . $tab['title'] . ' ('
                    . ($names === '' ? (string) __('empty') : (string) __('columns: %1', $names)) . ')',
            ];
        }
        $labels = array_column($options, 'label', 'value')
            + (array) json_decode((string) $this->cache->load(self::LABELS), true);
        $this->cache->save(
            (string) json_encode(array_slice($labels, 0, self::MAX_LABELS)),
            self::LABELS,
            [],
            self::CACHE_SECONDS
        );
        return $options;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function askToConnect(): array
    {
        return self::hint(__('Connect Google Sheets first, under Marketing > Automation > Connections.'));
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function hint(\Stringable|string $text): array
    {
        return [['value' => '', 'label' => (string) $text]];
    }
}
