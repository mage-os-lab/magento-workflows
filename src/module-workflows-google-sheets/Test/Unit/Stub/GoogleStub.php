<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGoogleSheets\Test\Unit\Stub;

use MageOS\Workflows\Model\Connection\ServiceAnswer;
use MageOS\Workflows\Test\Unit\Stub\ServiceClientStub;

/**
 * A spreadsheet with a filled, an empty and a chart tab
 */
class GoogleStub extends ServiceClientStub
{
    public const FILE = 'file-with-a-long-id-000001';

    /** @var array<int, array<int, string>> first row by tab */
    public array $firstRows = [0 => ['Order', 'Total', '', 'E-Mail', 'total'], 7 => []];
    /** @var array<string, ServiceAnswer|\Exception> what other calls answer, by a part of the URL */
    public array $answers = [];
    /** @var array<int, array<string, mixed>> what was added */
    public array $added = [];

    public function __construct()
    {
        parent::__construct($this->answer(...));
    }

    private function answer(string $method, string $url, string $body): ServiceAnswer
    {
        foreach ($this->answers as $part => $answer) {
            if (str_contains($url, $part)) {
                return $answer instanceof \Exception ? throw $answer : $answer;
            }
        }
        $data = json_decode($body, true);
        if (str_ends_with($url, '/token')) {
            return new ServiceAnswer(200, ['access_token' => 'ya29', 'expires_in' => 3599]);
        }
        if (str_ends_with($url, ':batchGetByDataFilter')) {
            return new ServiceAnswer(200, ['valueRanges' => array_map(fn (array $filter): array => [
                'valueRange' => array_filter(['values' => array_filter([
                    $this->firstRows[$filter['gridRange']['sheetId']],
                ])]),
                'dataFilters' => [$filter],
            ], $data['dataFilters'])]);
        }
        if (str_ends_with($url, ':batchUpdate')) {
            $this->added[] = $data['requests'][0]['appendCells'];
            return new ServiceAnswer(200, ['replies' => [[]]]);
        }
        if (str_contains($url, 'connection-test')) {
            return self::error(404, 'Requested entity was not found.');
        }
        return new ServiceAnswer(200, ['properties' => ['title' => 'Shop'], 'sheets' => [
            ['properties' => ['title' => 'Orders', 'sheetType' => 'GRID']],
            ['properties' => ['sheetId' => 5, 'title' => 'Chart', 'sheetType' => 'OBJECT']],
            ['properties' => ['sheetId' => 7, 'title' => 'New', 'sheetType' => 'GRID']],
        ]]);
    }

    public static function error(int $status, string $message, string $reason = ''): ServiceAnswer
    {
        return new ServiceAnswer($status, ['error' => [
            'code' => $status,
            'message' => $message,
            'details' => $reason === '' ? [] : [['links' => []], ['reason' => $reason]],
        ]]);
    }

    /**
     * The content of a key file
     */
    public static function key(string $type = 'service_account'): string
    {
        static $key = null;
        if ($key === null) {
            openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $key);
        }
        return (string) json_encode(['type' => $type, 'client_email' => 'flow@a.example', 'private_key' => $key]);
    }
}
