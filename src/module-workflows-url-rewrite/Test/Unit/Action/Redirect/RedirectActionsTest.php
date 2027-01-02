<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsUrlRewrite\Test\Unit\Action\Redirect;

use MageOS\WorkflowsUrlRewrite\Action\Redirect\CreateRedirect;
use MageOS\WorkflowsUrlRewrite\Action\Redirect\DeleteRedirects;
use MageOS\WorkflowsUrlRewrite\Model\RedirectAddress;
use MageOS\WorkflowsUrlRewrite\Model\Redirects;
use MageOS\WorkflowsUrlRewrite\Test\Unit\Stub\UrlRewriteTable;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\StoreScope;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\StubLockManager;
use MageOS\Workflows\Test\Unit\Stub\StubStores;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use Magento\Cms\Model\ResourceModel\Page;
use Magento\Framework\DataObject;
use Magento\UrlRewrite\Helper\UrlRewrite as UrlRewriteHelper;
use Magento\UrlRewrite\Model\UrlRewriteFactory;
use PHPUnit\Framework\TestCase;

class RedirectActionsTest extends TestCase
{
    private UrlRewriteTable $table;
    private CreateRedirect $create;
    private DeleteRedirects $delete;

    public function setUp(): void
    {
        $this->table = new UrlRewriteTable();
        $stores = new StubStores();
        $address = new RedirectAddress($stores, new class extends UrlRewriteHelper {
            public function __construct()
            {
            }

            public function validateRequestPath($requestPath)
            {
                return true;
            }
        });
        $factory = new class extends UrlRewriteFactory {
            public function __construct()
            {
            }

            public function create(array $data = [])
            {
                return new DataObject($data);
            }
        };
        $pages = new class extends Page {
            public function __construct()
            {
            }

            public function checkIdentifier($identifier, $storeId)
            {
                return $identifier === 'about' && $storeId === 2 ? 10 : false;
            }
        };
        $redirects = new Redirects($this->table, $factory, $this->table, $address, $pages, new StubLockManager());
        $scope = new StoreScope($stores);
        $this->create = new CreateRedirect($redirects, $address, $scope, $stores);
        $this->delete = new DeleteRedirects($redirects, $address, $scope);
    }

    public function testAllStoreViewsGetTheirOwnRow(): void
    {
        $result = $this->create(['from' => '/old.html', 'to' => '/new.html']);

        $this->assertTrue($result->isSuccess(), (string)$result->getError());
        $this->assertSame(2, $result->getOutput()['saved']);
        $this->assertSame(
            ['1: old.html -> new.html (301)', '2: old.html -> new.html (301)'],
            $this->table->toStrings()
        );
    }

    public function testOneStoreViewAndATemporaryRedirect(): void
    {
        $this->create(['from' => 'old', 'to' => 'https://example.com/?a=1', 'type' => '302', 'store_id' => '2']);

        $this->assertSame(['2: old -> https://example.com/?a=1 (302)'], $this->table->toStrings());
    }

    public function testAnExistingRedirectStaysUnlessReplacingIsChosen(): void
    {
        $this->table->add('old', 'first', 302);
        $config = ['from' => 'old', 'to' => 'new', 'store_id' => '1'];

        $this->assertSame('skipped', $this->create($config)->getStatus());
        $this->assertSame(['1: old -> first (302)'], $this->table->toStrings());

        $this->assertTrue($this->create($config + ['replace' => '1'])->isSuccess());
        $this->assertSame(['1: old -> new (301)'], $this->table->toStrings());

        $this->assertSame('skipped', $this->create($config + ['replace' => '1'])->getStatus());
    }

    public function testLaterFailureRollsBackAllStoresAndReleasesLock(): void
    {
        $this->table->failStore = 2;
        $config = ['from' => 'old', 'to' => 'new'];
        $this->assertTrue($this->create($config)->isFailure());
        $this->assertSame([], $this->table->rows);
        $this->table->failStore = null;
        $this->assertTrue($this->create($config)->isSuccess());
    }

    public function testCmsPagesAreCheckedInEveryStore(): void
    {
        $this->assertTrue($this->create(['from' => 'about/', 'to' => 'elsewhere'])->isFailure());
        $this->assertSame([], $this->table->rows);
    }

    public function testAPageIsNeverHidden(): void
    {
        $this->table->add('men.html', 'catalog/category/view/id/11', 0, 2);

        $result = $this->create(['from' => 'men.html', 'to' => 'new.html', 'replace' => '1']);

        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
        // not even the store view without that page was changed
        $this->assertCount(1, $this->table->rows);
    }

    public function testRedirectsThatLeadBackAreRefused(): void
    {
        $this->table->add('b', 'https://shop.test/c?x=1', 301);
        $this->table->add('c', 'a', 301);

        foreach (['a', 'a/', 'https://shop.test/a', 'b'] as $to) {
            $result = $this->create(['from' => 'a', 'to' => $to, 'store_id' => '1']);
            $this->assertStringContainsString('leads back', (string)$result->getError(), $to);
        }
    }

    public function testAnotherStoreMayHaveTheSamePath(): void
    {
        $config = ['from' => 'old', 'to' => 'HTTPS://shop.test/de/old', 'store_id' => '1'];
        $this->assertTrue($this->create($config)->isSuccess());
        $this->assertSame(['1: old -> https://shop.test/de/old (301)'], $this->table->toStrings());
    }

    public function testAChainCanReturnThroughAnotherStore(): void
    {
        $this->table->add('alt', 'weiter', 301, 2);
        $this->table->add('weiter', 'https://shop.test/old', 301, 2);
        $config = ['from' => 'old', 'to' => 'https://shop.test/de/alt', 'store_id' => '1'];
        $this->assertTrue($this->create($config)->isFailure());
    }

    public function testBadAddressesAreRefused(): void
    {
        $bad = [
            'other website' => ['https://example.com/old', 'new'],
            'query' => ['old?a=1', 'new'],
            'home page' => ['https://shop.test/', 'new'],
            'script' => ['old', 'javascript:alert(1)'],
            'no scheme' => ['old', '//example.com'],
            'line break' => ['old', "https://example.com/\r\nSet-Cookie: a=b"],
            'empty target' => ['old', '/'],
            'too long' => ['old', 'https://example.com/' . str_repeat('x', 255)],
            'empty variable' => ['', 'new'],
        ];
        foreach ($bad as $case => [$from, $to]) {
            $result = $this->create(['from' => $from, 'to' => $to]);

            $this->assertTrue($result->isFailure(), $case);
            $this->assertFalse($result->isRetryable(), $case);
        }
        $this->assertSame([], $this->table->rows);
    }

    public function testTheLongestShopAddressIsCutOff(): void
    {
        $this->create(['from' => 'https://shop.test/de/alt', 'to' => 'neu', 'store_id' => '2']);

        $this->assertSame(['2: alt -> neu (301)'], $this->table->toStrings());
    }

    public function testTheTestModeSavesNothing(): void
    {
        $result = $this->create->simulate($this->ctx(), ['from' => 'old', 'to' => 'new']);

        $this->assertSame('Redirect "old" to "new" (301)', $result->getOutput()['would']);
        $this->assertSame([], $this->table->rows);
    }

    public function testDeletingByOldOrNewAddress(): void
    {
        $this->table->add('a', 'new', 301);
        $this->table->add('b', 'new', 302, 2);
        $this->table->add('new', 'catalog/product/view/id/1');

        $this->assertTrue($this->delete(['address' => 'a'])->isFailure());
        $test = $this->delete->simulate($this->ctx(), ['address' => '/a', 'confirm' => '1']);
        $this->assertSame('Delete 1 redirect', $test->getOutput()['would']);
        $this->assertSame('skipped', $this->delete(['address' => 'new', 'confirm' => '1'])->getStatus());
        $this->assertCount(3, $this->table->rows);

        $this->assertSame(1, $this->delete(['address' => '/a', 'confirm' => '1'])->getOutput()['deleted']);
        $this->assertSame(
            1,
            $this->delete(['by' => 'new', 'address' => 'new', 'confirm' => '1'])->getOutput()['deleted']
        );
        $this->assertSame(['1: new -> catalog/product/view/id/1 (0)'], $this->table->toStrings());
    }

    public function testAnEmptyVariableDeletesNothing(): void
    {
        $this->table->add('a', 'new', 301);

        $this->assertTrue($this->delete(['by' => 'new', 'address' => '', 'confirm' => '1'])->isFailure());
        $this->assertCount(1, $this->table->rows);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function create(array $config): ActionResultInterface
    {
        return $this->create->execute($this->ctx(), $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function delete(array $config): ActionResultInterface
    {
        return $this->delete->execute($this->ctx(), $config);
    }

    private function ctx(): ExecutionContextInterface
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 1), [], [], ['id' => 1, 'name' => 'Test']);
    }
}
