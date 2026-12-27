<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGoogleSheets\Model;

use MageOS\Workflows\Api\ConnectionTypeInterface;

/**
 * A Google service account: an address of its own that a file can be shared with.
 */
class SheetsConnection implements ConnectionTypeInterface
{
    public const CODE = 'google_sheets';

    public function __construct(
        private readonly SheetsApi $api
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Google Sheets');
    }

    public function getDescription(): string
    {
        return (string) __('Adds rows to your spreadsheets.');
    }

    public function getValueLabel(): string
    {
        return (string) __('Key file');
    }

    public function isFile(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function getInstructions(): array
    {
        return [
            [
                'text' => (string) __('Create a project in Google Cloud, or choose one you have. It\'s free:'),
                'link' => (string) __('Open Google Cloud'),
                'url' => 'https://console.cloud.google.com/projectcreate',
            ],
            [
                'text' => (string) __('Click "Enable" to switch on Google Sheets for this project:'),
                'link' => (string) __('Open Google Sheets API'),
                'url' => 'https://console.cloud.google.com/apis/library/sheets.googleapis.com',
            ],
            [
                'text' => (string) __('Create a service account. Give it a name and skip the rest:'),
                'link' => (string) __('Open service accounts'),
                'url' => 'https://console.cloud.google.com/iam-admin/serviceaccounts',
            ],
            [
                'text' => (string) __(
                    'Open the account, then "Keys" > "Add key" > "Create new key" > "JSON". Google downloads the key '
                    . 'file. Choose it here.'
                ),
            ],
            [
                'text' => (string) __(
                    'You then see the address of the account. Share each spreadsheet with it as an editor, like with a '
                    . 'colleague.'
                ),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function check(string $value): array
    {
        $account = ServiceAccount::fromJson($value);
        $this->api->checkAccess($account);

        return ['email' => $account->email];
    }

    /**
     * @inheritDoc
     */
    public function describe(array $details): string
    {
        return empty($details['email'])
            ? ''
            : (string) __('Share your spreadsheets with %1 as an editor.', $details['email']);
    }
}
