<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGoogleSheets\Action;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\BatchCapableActionInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\NeedsSetupInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\OnceGuard;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Connection\ServiceException;
use MageOS\WorkflowsGoogleSheets\Model\ServiceAccount;
use MageOS\WorkflowsGoogleSheets\Model\SheetOptionSource;
use MageOS\WorkflowsGoogleSheets\Model\SheetsApi;
use MageOS\WorkflowsGoogleSheets\Model\SheetsConnection;

/**
 * sheet.add_row — adds a row to a tab of a Google Sheet
 */
class AddRow extends AbstractAction implements
    SimulateableActionInterface,
    BatchCapableActionInterface,
    ConfigFieldTypesInterface,
    DescribesOutputInterface,
    NeedsSetupInterface
{
    /** A loop adds many rows, Google allows 60 calls per minute */
    private const KEEP_COLUMNS_SECONDS = 30;

    /** @var array<string, array{columns: string[], until: int}> by setting */
    private array $known = [];

    public function __construct(
        private readonly SheetsApi $api,
        private readonly ConnectionStore $connectionStore,
        private readonly OnceGuard $onceGuard
    ) {
    }

    public function getCode(): string
    {
        return 'sheet.add_row';
    }

    public function getLabel(): string
    {
        return (string) __('Add Row to Google Sheet');
    }

    public function getDescription(): string
    {
        return (string) __('Adds a row with values you choose at the end of a spreadsheet.');
    }

    public function getGroup(): string
    {
        return (string) __('Google Sheets');
    }

    /**
     * @inheritDoc
     */
    public function getMissingSetup(): ?array
    {
        return $this->connectionStore->hasType(SheetsConnection::CODE) ? null : [
            'text' => (string) __('Needs a Google account. None is connected yet.'),
            'path' => 'mageos_workflows/connection/index',
            'resource' => 'MageOS_Workflows::secrets',
        ];
    }

    public function getConfigForm(): array
    {
        $addresses = [];
        foreach ($this->connectionStore->getList(SheetsConnection::CODE) as $connection) {
            $addresses[] = $connection->details['email'] ?? $connection->name;
        }
        $help = $addresses === []
            ? __('Share the spreadsheet with the connected Google account and give it edit access.')
            : __('First share the file in Google with %1 as an editor.', implode(__(' or ')->render(), array_unique($addresses)));
        return [
            [
                'name' => 'sheet',
                'label' => (string) __('Spreadsheet'),
                'type' => 'select',
                'required' => true,
                'connection' => SheetsConnection::CODE,
                'options_search' => ['source' => 'google_sheet_tabs', 'min_chars' => 0],
                'placeholder' => (string) __('Paste the link of your Google Sheet'),
                'help' => (string) $help,
            ],
            [
                'name' => 'values',
                'label' => (string) __('Values'),
                'type' => 'textarea',
                'required' => true,
                // An editor that knows this shows one field per column, the value stays the same
                'columns' => ['source' => 'google_sheet_columns', 'of' => 'sheet'],
                'placeholder' => "Order = 000000123\nTotal = 59.90",
                'help' => (string) __(
                    'One line per column: its name in the first row of the sheet, "=" and the value. '
                    . 'In an empty sheet, the names become the first row.'
                ),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getConfigFieldTypes(): array
    {
        return ['values' => self::LINES];
    }

    public function getOutputFields(): array
    {
        return ['url' => (string) __('Link to the sheet')];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        try {
            [$target, $account, $values] = $this->read($config);
            $rows = $this->getRows($account, $target, $values);
        } catch (LocalizedException $e) {
            return $this->toFailure($e);
        }

        if (!$this->onceGuard->claim($ctx, $this->stepKey($ctx))) {
            return ActionResult::skipped((string) __('This row was already added.'));
        }
        try {
            $this->api->addRows($account, $target['file'], $target['tab'], $rows);
        } catch (LocalizedException $e) {
            if ($e instanceof ServiceException && $e->isUnclear()) {
                return ActionResult::failure(
                    (string) __('%1 Check the sheet: nobody knows whether the row was added.', $e->getMessage())
                );
            }
            $this->onceGuard->release($ctx, $this->stepKey($ctx));
            return $this->toFailure($e);
        }
        if (count($rows) > 1) {
            $this->known = [];
        }
        return ActionResult::success(['url' => $this->getUrl($target)]);
    }

    /**
     * Reads the first row of the sheet, so a wrong column shows up in a test
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        try {
            [$target, $account, $values] = $this->read($config);
            $this->getRows($account, $target, $values);
        } catch (LocalizedException $e) {
            return $this->toFailure($e);
        }
        $pairs = array_map(
            static fn (int|string $name, string $value): string => $name . ': ' . $value,
            array_keys($values),
            $values
        );
        return $this->simulated(
            (string) __('Add a row to the sheet (%1)', implode(', ', $pairs)),
            ['url' => $this->getUrl($target)]
        );
    }

    /**
     * @param array<string, mixed> $config
     * @return array{
     *     0: array{connection: string, file: string, tab: int},
     *     1: ServiceAccount,
     *     2: array<array-key, string>
     * }
     * @throws LocalizedException
     */
    private function read(array $config): array
    {
        foreach (['sheet', 'values'] as $field) {
            if ($this->stringConfig($config, $field) === null) {
                throw new LocalizedException(__('%1', $this->missingConfig($field)->getError()));
            }
        }
        $target = SheetOptionSource::parse((string) $config['sheet']);
        if ($target === null) {
            throw new LocalizedException(__('Choose the spreadsheet again: paste its link and pick a sheet.'));
        }
        $key = $this->connectionStore->getValue($target['connection'], SheetsConnection::CODE);
        if ($key === null) {
            throw new LocalizedException(__(
                'The Google account "%1" is not connected. Connect it under Marketing > Automation > Connections.',
                $target['connection']
            ));
        }
        return [$target, ServiceAccount::fromJson($key), $this->getValues((string) $config['values'])];
    }

    /**
     * @return array<array-key, string> column => value
     * @throws LocalizedException
     */
    private function getValues(string $text): array
    {
        $values = json_decode($text, true);
        if (is_array($values)) {
            return array_map(
                static fn (mixed $value): string => is_scalar($value) ? (string) $value : (string) json_encode($value),
                array_filter($values, static fn (mixed $value): bool => $value !== null)
            );
        }
        $values = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$name, $value] = array_map('trim', explode('=', $line, 2)) + [1 => null];
            if ($value === null || $name === '') {
                throw new LocalizedException(__('Write "column = value" instead of "%1".', trim($line)));
            }
            if (isset($values[$name])) {
                $this->refuseSecondValue($name);
            }
            $values[$name] = $value;
        }
        return $values;
    }

    /**
     * @throws LocalizedException
     */
    private function refuseSecondValue(string $column): never
    {
        throw new LocalizedException(__('The column "%1" has two values.', $column));
    }

    /**
     * The row in the order of the columns, in an empty sheet below the names
     *
     * @param array{connection: string, file: string, tab: int} $target
     * @param array<array-key, string> $values
     * @return array<int, array<int, string|int|float|null>>
     * @throws LocalizedException
     */
    private function getRows(ServiceAccount $account, array $target, array $values): array
    {
        $columns = $this->getColumns($account, $target);
        if ($columns === []) {
            return [array_map('strval', array_keys($values)), array_map($this->toCell(...), array_values($values))];
        }
        $positions = array_flip(array_reverse(array_map($this->normalize(...), $columns), true));
        $row = array_fill(0, count($columns), null);
        $filled = [];
        foreach ($values as $name => $value) {
            $position = $positions[$this->normalize((string) $name)] ?? null;
            if ($position === null) {
                throw new LocalizedException(__(
                    'The sheet has no column "%1". Its first row has: %2.',
                    $name,
                    implode(', ', array_filter($columns, static fn (string $column): bool => trim($column) !== ''))
                ));
            }
            if (isset($filled[$position])) {
                $this->refuseSecondValue((string) $name);
            }
            $filled[$position] = true;
            $row[$position] = $this->toCell($value);
        }
        return [$row];
    }

    /**
     * @param array{connection: string, file: string, tab: int} $target
     * @return string[]
     * @throws LocalizedException
     */
    private function getColumns(ServiceAccount $account, array $target): array
    {
        $setting = implode('/', $target);
        if (($this->known[$setting]['until'] ?? 0) < time()) {
            $rows = $this->api->getFirstRows($account, $target['file'], [$target['tab']]);
            $this->known[$setting] = [
                'columns' => $rows[$target['tab']] ?? [],
                'until' => time() + self::KEEP_COLUMNS_SECONDS,
            ];
        }
        return $this->known[$setting]['columns'];
    }

    private function normalize(string $column): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $column)));
    }

    /**
     * Numbers become numbers, so the sheet can add them up. An order number like 000000012 stays a text.
     */
    private function toCell(string $value): string|int|float|null
    {
        if (!preg_match('/^-?(0|[1-9]\d{0,14})(\.\d+)?$/', $value)) {
            return $value === '' ? null : $value;
        }
        return str_contains($value, '.') ? (float) $value : (int) $value;
    }

    /**
     * @param array{connection: string, file: string, tab: int} $target
     */
    private function getUrl(array $target): string
    {
        return 'https://docs.google.com/spreadsheets/d/' . $target['file'] . '/edit#gid=' . $target['tab'];
    }

    private function toFailure(LocalizedException $e): ActionResult
    {
        return ActionResult::failure($e->getMessage(), $e instanceof ServiceException && $e->isTemporary());
    }
}
