<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGoogleSheets\Model;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Option\AbstractOptionSource;

/**
 * The columns of the tab that a step writes to. The query is the value of its "Spreadsheet" setting.
 */
class ColumnOptionSource extends AbstractOptionSource
{
    public function __construct(
        private readonly SheetsApi $api,
        private readonly ConnectionStore $connectionStore
    ) {
    }

    public function getCode(): string
    {
        return 'google_sheet_columns';
    }

    /**
     * An entry without a value says why there are no columns. A sheet without any is empty.
     *
     * @inheritDoc
     */
    public function fetch(?string $query = null): array
    {
        $target = SheetOptionSource::parse((string) $query);
        if ($target === null) {
            return [];
        }
        $key = $this->connectionStore->getValue($target['connection'], SheetsConnection::CODE);
        if ($key === null) {
            return SheetOptionSource::askToConnect();
        }
        try {
            $rows = $this->api->getFirstRows(ServiceAccount::fromJson($key), $target['file'], [$target['tab']]);
        } catch (LocalizedException $e) {
            return SheetOptionSource::hint($e->getMessage());
        }
        $options = [];
        foreach ($rows[$target['tab']] ?? [] as $column) {
            $name = trim((string) preg_replace('/\s+/u', ' ', $column));
            if ($name !== '') {
                $options[mb_strtolower($name)] ??= ['value' => $name, 'label' => $name];
            }
        }
        return array_values($options);
    }

    /**
     * @inheritDoc
     */
    protected function loadOptions(): array
    {
        return [];
    }
}
