<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGoogleSheets\Test\Integration;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * An order becomes a row in a Google sheet
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class RowTest extends TestCase
{
    use RunsWorkflows;

    private MockHandler $google;

    /** @var array<int, array{request: RequestInterface}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->holdQueue();
        $this->google = new MockHandler();
        $this->replaceHttpClient($this->google, $this->sent);
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $key);
        $this->om()->get(ConnectionStore::class)->save('Office', 'google_sheets', (string) json_encode([
            'type' => 'service_account',
            'client_email' => 'flow@shop.example',
            'private_key' => $key,
        ]));
        $this->google->append(new Response(200, [], '{"access_token": "ya29.short", "expires_in": 3599}'));
    }

    public function testARowInTheOrderOfTheColumns(): void
    {
        $id = $this->startWith("Total = {{ trigger.grand_total }}\nOrder = {{ trigger.increment_id }}");
        $this->google->append(
            new Response(200, [], (string) json_encode(['valueRanges' => [[
                'valueRange' => ['values' => [['Order', 'Note', 'Total']]],
                'dataFilters' => [['gridRange' => ['sheetId' => 7]]],
            ]]])),
            new Response(200, [], '{"replies": [{}]}')
        );
        $this->work();

        self::assertSame(['complete', ['complete', 'complete']], $this->outcome($id), $this->onlyRun($id)['error']);
        $sent = array_map(static fn (array $call): string => (string) $call['request']->getUri(), $this->sent);
        self::assertStringContainsString('oauth2.googleapis.com', $sent[0]);
        self::assertStringEndsWith('/1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789:batchUpdate', $sent[2]);
        self::assertSame('Bearer ya29.short', $this->sent[2]['request']->getHeaderLine('Authorization'));
        $cells = json_decode((string) $this->sent[2]['request']->getBody(), true)['requests'][0]['appendCells'];
        self::assertSame(7, $cells['sheetId']);
        self::assertSame(
            [['userEnteredValue' => ['numberValue' => 100000001]], [], ['userEnteredValue' => ['numberValue' => 100]]],
            $cells['rows'][0]['values']
        );
    }

    public function testAFileThatIsNotSharedFails(): void
    {
        $id = $this->startWith('Order = {{ trigger.increment_id }}');
        $this->google->append(new Response(403, [], '{"error": {"code": 403, "message": "No permission"}}'));
        $this->work();

        self::assertSame(['failed', ['failed']], $this->outcome($id));
        self::assertStringContainsString('Share the file with flow@shop.example', $this->onlyRun($id)['error']);
        self::assertStringNotContainsString('ya29', (string) json_encode($this->onlyRun($id)));
    }

    private function startWith(string $values): int
    {
        $id = $this->workflow('sales.order.comment_added', 'sales_order', [
            ['sheet.add_row', ['sheet' => 'Office/1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789/7', 'values' => $values]],
            ['order.add_comment', ['comment' => 'In the sheet']],
        ]);
        $order = $this->seededOrder();
        $order->addCommentToStatusHistory('Go');
        $order->save();
        return $id;
    }
}
