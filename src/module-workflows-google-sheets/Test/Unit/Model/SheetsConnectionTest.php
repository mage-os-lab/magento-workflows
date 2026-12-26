<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGoogleSheets\Test\Unit\Model;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Connection\ServiceAnswer;
use MageOS\Workflows\Test\Unit\Stub\ArrayCache;
use MageOS\Workflows\Test\Unit\Stub\ConnectionStoreStub;
use MageOS\WorkflowsGoogleSheets\Model\ColumnOptionSource;
use MageOS\WorkflowsGoogleSheets\Model\ServiceAccount;
use MageOS\WorkflowsGoogleSheets\Model\SheetOptionSource;
use MageOS\WorkflowsGoogleSheets\Model\SheetsApi;
use MageOS\WorkflowsGoogleSheets\Model\SheetsConnection;
use MageOS\WorkflowsGoogleSheets\Test\Unit\Stub\GoogleStub;
use PHPUnit\Framework\TestCase;

class SheetsConnectionTest extends TestCase
{
    private const LINK = 'https://docs.google.com/spreadsheets/d/' . GoogleStub::FILE . '/edit?gid=0#gid=0';
    private const ORDERS = 'Google/' . GoogleStub::FILE . '/0';

    private GoogleStub $google;
    private SheetsApi $api;
    private ConnectionStoreStub $store;

    public function setUp(): void
    {
        $this->google = new GoogleStub();
        $this->api = new SheetsApi($this->google);
        $this->store = new ConnectionStoreStub();
    }

    public function testTheKeySignsTheRequestForAccess(): void
    {
        $this->assertSame(['email' => 'flow@a.example'], (new SheetsConnection($this->api))->check(GoogleStub::key()));

        $request = $this->google->requests[0];
        $this->assertSame('https://oauth2.googleapis.com/token', $request['url']);
        parse_str($request['body'], $form);
        [$header, $claims, $signature] = array_map(
            static fn (string $part): string => (string) base64_decode(strtr($part, '-_', '+/')),
            explode('.', $form['assertion'])
        );
        $claims = json_decode($claims, true);
        $this->assertSame('RS256', json_decode($header, true)['alg']);
        $this->assertSame('flow@a.example', $claims['iss']);
        $this->assertSame(3600, $claims['exp'] - $claims['iat']);
        $this->assertSame(1, openssl_verify(
            substr($form['assertion'], 0, (int) strrpos($form['assertion'], '.')),
            $signature,
            openssl_pkey_get_details(openssl_pkey_get_private(
                json_decode(GoogleStub::key(), true)['private_key']
            ))['key'],
            OPENSSL_ALGO_SHA256
        ));
        $this->assertSame('Bearer ya29', $this->google->requests[1]['headers']['Authorization']);
    }

    public function testRefusesOtherFilesAndKeys(): void
    {
        $this->assertStringContainsString('not a key file', $this->failure('PNG'));
        $this->assertStringContainsString('something else', $this->failure(GoogleStub::key('authorized_user')));
        $this->assertStringContainsString('damaged', $this->failure(
            '{"type": "service_account", "client_email": "a", "private_key": "x"}'
        ));
        // OpenSSL would open the file on the server
        $file = (string) tempnam(sys_get_temp_dir(), 'key');
        $key = json_decode(GoogleStub::key(), true);
        file_put_contents($file, $key['private_key']);
        $answer = $this->failure((string) json_encode(['private_key' => 'file://' . $file] + $key));
        unlink($file);
        $this->assertStringContainsString('damaged', $answer);
        $this->google->answers['/token'] = new ServiceAnswer(400, ['error' => 'invalid_grant']);
        $this->assertStringContainsString('Create a new key', $this->failure(GoogleStub::key()));
        $this->google->answers = ['connection-test' => GoogleStub::error(403, 'x', 'SERVICE_DISABLED')];
        $this->assertStringContainsString('switched off', $this->failure(GoogleStub::key()));
    }

    public function testAskForAccessOnlyOnceAnHour(): void
    {
        $account = ServiceAccount::fromJson(GoogleStub::key());
        $this->api->getFirstRows($account, GoogleStub::FILE, [0]);
        $this->api->getFirstRows($account, GoogleStub::FILE, [0]);

        $this->assertCount(3, $this->google->requests);
    }

    public function testAPastedLinkOffersTheSheetsOfTheFile(): void
    {
        $source = $this->source();
        $this->assertSame(
            [
                self::ORDERS => 'Shop > Orders (columns: Order, Total, E-Mail, total)',
                'Google/' . GoogleStub::FILE . '/7' => 'Shop > New (empty)',
            ],
            array_column($source->fetch(self::LINK), 'label', 'value')
        );
        $this->assertTrue($source->hasValue(self::ORDERS));

        // What was chosen keeps its name while Google can't be asked, and can be found again
        $this->google->answers['/' . GoogleStub::FILE] = GoogleStub::error(503, 'x');
        $this->assertSame([self::ORDERS], array_column($source->fetch(self::ORDERS), 'value'));
        $this->assertSame([self::ORDERS], array_column($source->fetch('orders'), 'value'));
    }

    public function testSaysWhatIsMissing(): void
    {
        $source = $this->source();
        $this->assertStringContainsString('Paste the link', $this->hint($source, ''));
        $this->assertStringContainsString('not the link', $this->hint($source, 'https://example.com/sheet'));
        $this->google->answers['/' . GoogleStub::FILE] = GoogleStub::error(403, 'The caller does not have permission');
        $this->assertStringContainsString('Share the file with flow@a.example', $this->hint($source, self::LINK));
        $this->store->rows = [];
        $this->assertStringContainsString('Connect Google Sheets first', $this->hint($source, self::LINK));
    }

    public function testOffersEachColumnOnce(): void
    {
        $this->source();
        $columns = new ColumnOptionSource($this->api, $this->store);

        $this->assertSame(['Order', 'Total', 'E-Mail'], array_column($columns->fetch(self::ORDERS), 'value'));
        $this->assertSame([], $columns->fetch());
    }

    public function testASheetThatCannotBeReadIsNotEmpty(): void
    {
        $this->source();
        $columns = new ColumnOptionSource($this->api, $this->store);

        $gone = $columns->fetch('Gone/' . GoogleStub::FILE . '/0');
        $this->assertSame(['', 'Connect Google Sheets first, under Marketing > Automation > Connections.'], array_values($gone[0]));
        $this->google->answers['/values:batchGetByDataFilter'] = GoogleStub::error(503, 'x');
        $failed = $columns->fetch(self::ORDERS);
        $this->assertSame('', $failed[0]['value']);
        $this->assertTrue($failed[0]['label'] !== '');
    }

    private function source(): SheetOptionSource
    {
        $this->store->save('Google', SheetsConnection::CODE, GoogleStub::key());

        return new SheetOptionSource($this->api, $this->store, new ArrayCache());
    }

    private function hint(SheetOptionSource $source, string $query): string
    {
        $options = $source->fetch($query);
        $this->assertSame([''], array_column($options, 'value'));

        return $options[0]['label'];
    }

    private function failure(string $value): string
    {
        try {
            (new SheetsConnection(new SheetsApi($this->google)))->check($value);
        } catch (LocalizedException $e) {
            return $e->getMessage();
        }
        return '';
    }
}
