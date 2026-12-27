<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGoogleSheets\Test\Unit\Action;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Connection\ServiceException;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\FakeOnceGuard;
use MageOS\Workflows\Test\Unit\Stub\ConnectionStoreStub;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsGoogleSheets\Action\AddRow;
use MageOS\WorkflowsGoogleSheets\Model\SheetsApi;
use MageOS\WorkflowsGoogleSheets\Model\SheetsConnection;
use MageOS\WorkflowsGoogleSheets\Test\Unit\Stub\GoogleStub;
use PHPUnit\Framework\TestCase;

class AddRowTest extends TestCase
{
    private GoogleStub $google;
    private AddRow $action;

    public function setUp(): void
    {
        $this->google = new GoogleStub();
        $store = new ConnectionStoreStub();
        $store->save('Google', SheetsConnection::CODE, GoogleStub::key(), ['email' => 'flow@a.example']);
        $this->action = new AddRow(new SheetsApi($this->google), $store, new FakeOnceGuard());
    }

    public function testSetupNeedsASheetsAccountEvenWhenOtherServicesAreConnected(): void
    {
        $store = new ConnectionStoreStub();
        $store->save('Team', 'chat', 'fixture');
        $action = new AddRow(new SheetsApi($this->google), $store, new FakeOnceGuard());
        $this->assertNotNull($action->getMissingSetup());
        $this->assertStringContainsString('edit access', $action->getConfigForm()[0]['help']);
        $store->save('Reports', SheetsConnection::CODE, GoogleStub::key());
        $this->assertNull($action->getMissingSetup());
    }

    public function testValuesGoBelowTheirColumns(): void
    {
        $result = $this->execute("e-mail = a=b@example.com\n\nTOTAL= 39.50\nOrder = 000000012");

        $this->assertSame(
            'https://docs.google.com/spreadsheets/d/' . GoogleStub::FILE . '/edit#gid=0',
            $result->getOutput()['url']
        );
        $this->assertSame(
            [
                'sheetId' => 0,
                'rows' => [['values' => [
                    ['userEnteredValue' => ['stringValue' => '000000012']],
                    ['userEnteredValue' => ['numberValue' => 39.5]],
                    [],
                    ['userEnteredValue' => ['stringValue' => 'a=b@example.com']],
                    [],
                ]]],
                'fields' => 'userEnteredValue',
            ],
            $this->google->added[0]
        );
    }

    /**
     * =IMPORTXML(...) in a customer's name could send the sheet to somebody else
     */
    public function testATextIsNeverAFormula(): void
    {
        $this->execute('{"Order": "=1+1", "Total": "+49 1", "E-Mail": 5}');

        $this->assertSame(
            [['stringValue' => '=1+1'], ['stringValue' => '+49 1'], ['numberValue' => 5]],
            array_column($this->google->added[0]['rows'][0]['values'], 'userEnteredValue')
        );
    }

    public function testAnEmptySheetGetsItsFirstRow(): void
    {
        $this->execute("Order = 1\n2026 = x", 7);

        $this->assertCount(2, $this->google->added[0]['rows']);
        $this->assertSame(
            [['stringValue' => 'Order'], ['stringValue' => '2026']],
            array_column($this->google->added[0]['rows'][0]['values'], 'userEnteredValue')
        );
        $this->google->firstRows[7] = ['Order', '2026'];
        $this->execute('Order = 2', 7, 'run-2');
        $this->assertCount(1, $this->google->added[1]['rows']);
    }

    public function testMistakesAreExplainedAndAddNothing(): void
    {
        $mistakes = [
            'no column "Ordre". Its first row has: Order, Total, E-Mail, total.' => 'Ordre = 1',
            'instead of "Order"' => 'Order',
            '"Order" has two values' => "Order = 1\nOrder = 2",
            '"order" has two values' => "Order = 1\norder = 2",
            '"ORDER" has two values' => '{"Order": 1, "ORDER": 2}',
            '"Values" is empty' => ' ',
        ];
        foreach ($mistakes as $message => $values) {
            foreach (['execute', 'simulate'] as $method) {
                $result = $this->call($method, $values, 0, 'run');
                $this->assertStringContainsString($message, (string) $result->getError());
                $this->assertFalse($result->isRetryable());
            }
        }
        $this->assertSame([], $this->google->added);
    }

    public function testNothingIsAddedTwiceForOneStep(): void
    {
        $this->execute('Order = 1');
        $this->assertSame('skipped', $this->execute('Order = 1')->getStatus());
        $this->assertCount(1, $this->google->added);
    }

    public function testTriesAgainOnlyWhenTheRowIsSurelyMissing(): void
    {
        $this->google->answers[':batchUpdate'] = GoogleStub::error(503, 'x');
        $this->assertTrue($this->execute('Order = 1')->isRetryable());

        $this->google->answers[':batchUpdate'] = new ServiceException(__('Google didn\'t answer in time.'), true, true);
        $result = $this->execute('Order = 1');
        $this->assertFalse($result->isRetryable());
        $this->assertStringContainsString('Check the sheet', (string) $result->getError());
    }

    public function testTheTestModeOnlyReads(): void
    {
        $result = $this->call('simulate', "Order = 1\nTotal = 2", 0, 'run');

        $this->assertSame('Add a row to the sheet (Order: 1, Total: 2)', $result->getOutput()['would']);
        $this->assertSame([], $this->google->added);
    }

    public function testTheFormNamesTheAddressToShareWith(): void
    {
        $this->assertStringContainsString('flow@a.example', $this->action->getConfigForm()[0]['help']);
    }

    private function execute(string $values, int $tab = 0, string $run = 'run'): ActionResultInterface
    {
        return $this->call('execute', $values, $tab, $run);
    }

    private function call(string $method, string $values, int $tab, string $run): ActionResultInterface
    {
        return $this->action->$method(
            new ExecutionContext(new WorkflowExecutionStub($run)),
            ['sheet' => 'Google/' . GoogleStub::FILE . '/' . $tab, 'values' => $values]
        );
    }
}
