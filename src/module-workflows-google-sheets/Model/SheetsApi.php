<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGoogleSheets\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use MageOS\Workflows\Model\Connection\ServiceAnswer;
use MageOS\Workflows\Model\Connection\ServiceClient;
use MageOS\Workflows\Model\Connection\ServiceException;

/**
 * The calls of the Google Sheets API that workflows need, and its errors in plain words.
 *
 * @see https://developers.google.com/workspace/sheets/api/reference/rest
 */
class SheetsApi
{
    private const SCOPE = 'https://www.googleapis.com/auth/spreadsheets';
    /** The key file names an address, too. Nobody should be able to change where the signature goes. */
    private const AUDIENCE = 'https://oauth2.googleapis.com/token';
    /** Google allows 60 calls per minute and doesn't say how long to wait */
    private const BREAK_AT_LIMIT = 20;
    private const MAX_TABS = 50;

    /** @var array<string, array{token: string, until: int}> by key */
    private array $access = [];

    public function __construct(
        private readonly ServiceClient $client,
        private readonly string $address = 'https://sheets.googleapis.com/v4/spreadsheets/',
        private readonly string $tokenAddress = self::AUDIENCE
    ) {
    }

    /**
     * Does Google accept the key, and is the API switched on?
     *
     * @throws LocalizedException
     */
    public function checkAccess(ServiceAccount $account): void
    {
        $answer = $this->send($account, 'GET', 'connection-test?fields=spreadsheetId');
        // The file doesn't exist. What counts is that Google looked for it.
        if (!in_array($answer->status, [400, 403, 404], true) || $this->isSwitchedOff($answer)) {
            $this->refuseErrors($account, $answer);
        }
    }

    /**
     * The tabs of a file with the texts in their first row
     *
     * @return array{title: string, tabs: array<int, array{title: string, columns: string[]}>} tabs by ID
     * @throws LocalizedException
     */
    public function getFile(ServiceAccount $account, string $fileId): array
    {
        $file = $this->call(
            $account,
            'GET',
            $fileId . '?fields=' . rawurlencode('properties.title,sheets.properties(sheetId,title,sheetType)')
        );
        $tabs = [];
        foreach ((array) ($file['sheets'] ?? []) as $sheet) {
            // A tab can also be a chart
            if (($sheet['properties']['sheetType'] ?? 'GRID') === 'GRID' && count($tabs) < self::MAX_TABS) {
                $tabs[(int) ($sheet['properties']['sheetId'] ?? 0)] = [
                    'title' => (string) ($sheet['properties']['title'] ?? ''),
                    'columns' => [],
                ];
            }
        }
        foreach ($this->getFirstRows($account, $fileId, array_keys($tabs)) as $tabId => $columns) {
            $tabs[$tabId]['columns'] = $columns;
        }
        return ['title' => (string) ($file['properties']['title'] ?? ''), 'tabs' => $tabs];
    }

    /**
     * @param int[] $tabIds
     * @return array<int, string[]> by tab ID, tabs without a first row are missing
     * @throws LocalizedException
     */
    public function getFirstRows(ServiceAccount $account, string $fileId, array $tabIds): array
    {
        if ($tabIds === []) {
            return [];
        }
        $answer = $this->call($account, 'POST', $fileId . '/values:batchGetByDataFilter', [
            'dataFilters' => array_map(
                static fn (int $tabId): array => [
                    'gridRange' => ['sheetId' => $tabId, 'startRowIndex' => 0, 'endRowIndex' => 1],
                ],
                $tabIds
            ),
            'majorDimension' => 'ROWS',
        ]);
        $rows = [];
        foreach ((array) ($answer['valueRanges'] ?? []) as $range) {
            $columns = $range['valueRange']['values'][0] ?? [];
            if (is_array($columns) && $columns !== []) {
                $rows[(int) ($range['dataFilters'][0]['gridRange']['sheetId'] ?? 0)] = array_map('strval', $columns);
            }
        }
        return $rows;
    }

    /**
     * Adds rows below the last one, always from the first column on
     *
     * @param array<int, array<int, string|int|float|null>> $rows a text is stored as text, never as a formula
     * @throws LocalizedException
     */
    public function addRows(ServiceAccount $account, string $fileId, int $tabId, array $rows): void
    {
        $toCell = static fn (string|int|float|null $value): array|\stdClass => match (true) {
            $value === null || $value === '' => new \stdClass(),
            is_string($value) => ['userEnteredValue' => ['stringValue' => $value]],
            default => ['userEnteredValue' => ['numberValue' => $value]],
        };
        $this->call($account, 'POST', $fileId . ':batchUpdate', [
            'requests' => [[
                'appendCells' => [
                    'sheetId' => $tabId,
                    'rows' => array_map(static fn (array $row): array => ['values' => array_map($toCell, $row)], $rows),
                    'fields' => 'userEnteredValue',
                ],
            ]],
        ]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    private function call(ServiceAccount $account, string $method, string $path, array $data = []): array
    {
        $answer = $this->send($account, $method, $path, $data);
        $this->refuseErrors($account, $answer);

        return $answer->data;
    }

    /**
     * @param array<string, mixed> $data
     * @throws LocalizedException
     */
    private function send(ServiceAccount $account, string $method, string $path, array $data = []): ServiceAnswer
    {
        return $this->client->send(
            'Google',
            $method,
            $this->address . $path,
            ['Authorization' => 'Bearer ' . $this->getAccess($account)]
                + ($data === [] ? [] : ['Content-Type' => 'application/json']),
            $data === [] ? '' : (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            self::BREAK_AT_LIMIT
        );
    }

    /**
     * Access lasts an hour. It's kept in memory only, because a cache would store it unencrypted.
     *
     * @throws LocalizedException
     */
    private function getAccess(ServiceAccount $account): string
    {
        $known = $this->access[$account->email] ?? null;
        if ($known !== null && $known['until'] > time()) {
            return $known['token'];
        }
        $answer = $this->client->send(
            'Google',
            'POST',
            $this->tokenAddress,
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $account->sign(self::SCOPE, self::AUDIENCE, time()),
            ])
        );
        $token = $answer->data['access_token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new ServiceException(...$this->explainRefusedKey($answer));
        }
        $this->access[$account->email] = [
            'token' => $token,
            'until' => time() + (int) ($answer->data['expires_in'] ?? 0) - 60,
        ];
        return $token;
    }

    /**
     * @return array{0: Phrase, 1: bool}
     */
    private function explainRefusedKey(ServiceAnswer $answer): array
    {
        $details = (string) ($answer->data['error_description'] ?? '');
        if ($answer->status === 429 || $answer->status >= 500) {
            return [__('Google has a problem at the moment (%1).', $answer->status), true];
        }
        // "Token must be a short-lived token (60 minutes) and in a reasonable timeframe"
        if (str_contains($details, 'iat and exp')) {
            return [__('Google refuses the key because the clock of your server is wrong.'), false];
        }
        return [
            __('Google doesn\'t accept the key. It was deleted, or the service account was. Create a new key.'),
            false,
        ];
    }

    /**
     * @throws ServiceException
     */
    private function refuseErrors(ServiceAccount $account, ServiceAnswer $answer): void
    {
        if ($answer->status >= 200 && $answer->status < 300) {
            return;
        }
        $message = (string) ($answer->data['error']['message'] ?? '');
        if ($answer->status === 401) {
            unset($this->access[$account->email]);
        }
        throw new ServiceException(
            match (true) {
                $this->isSwitchedOff($answer) => __(
                    'The Google Sheets API is switched off in your Google Cloud project. Switch it on, wait a minute '
                    . 'and try again.'
                ),
                $answer->status === 403 => __(
                    'Google doesn\'t let the account write to this file. Share the file with %1 as an editor.',
                    $account->email
                ),
                $answer->status === 404 => __('Google doesn\'t find this file. It was deleted, or the link is wrong.'),
                $answer->status === 401 => __('Google ended the access. Trying again starts a new one.'),
                $answer->status === 429 => __('Google gets too many requests at the moment.'),
                $answer->status >= 500, $message === '' => __(
                    'Google has a problem at the moment (%1).',
                    $answer->status
                ),
                str_contains($message, 'not supported for this document') => __(
                    'This is an Excel file. Open it in Google Sheets and choose File > Save as Google Sheets.'
                ),
                str_contains($message, 'No grid with id') => __(
                    'The sheet inside the file was deleted. Choose another one.'
                ),
                default => __('Google answered: %1', $message),
            },
            in_array($answer->status, [401, 429], true) || $answer->status >= 500
        );
    }

    private function isSwitchedOff(ServiceAnswer $answer): bool
    {
        foreach ((array) ($answer->data['error']['details'] ?? []) as $detail) {
            if (($detail['reason'] ?? '') === 'SERVICE_DISABLED') {
                return true;
            }
        }
        return false;
    }
}
