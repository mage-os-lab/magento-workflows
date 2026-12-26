<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Redirect;

use Magento\UrlRewrite\Model\UrlFinderInterface;
use MageOS\WorkflowsActionsCore\Test\Integration\Action\ActionTestCase;
use MageOS\WorkflowsUrlRewrite\Action\Redirect\CreateRedirect;
use MageOS\WorkflowsUrlRewrite\Action\Redirect\DeleteRedirects;

/**
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class RedirectActionsTest extends ActionTestCase
{
    /**
     * @magentoDataFixture Magento/Store/_files/second_store.php
     */
    public function testARedirectIsCreatedReplacedAndDeleted(): void
    {
        $create = $this->resolve(CreateRedirect::class);
        $ctx = $this->buildContext(1);

        $create->execute($ctx, ['from' => 'workflow-other', 'to' => 'elsewhere']);
        $created = $create->execute($ctx, ['from' => 'workflow-old', 'to' => 'workflow-new']);
        $this->assertTrue($created->isSuccess(), (string)$created->getError());
        $this->assertSame(2, $created->getOutput()['saved']);
        $this->assertSame('workflow-new', $this->target('workflow-old'));
        // a new redirect leaves the others alone
        $this->assertSame('elsewhere', $this->target('workflow-other'));

        $config = ['from' => 'workflow-old', 'to' => 'workflow-newer'];
        $this->assertSame('skipped', $create->execute($ctx, $config)->getStatus());
        $this->assertTrue($create->execute($ctx, $config + ['replace' => '1'])->isSuccess());
        $this->assertSame('workflow-newer', $this->target('workflow-old'));

        $delete = $this->resolve(DeleteRedirects::class);
        $config = ['address' => 'workflow-old', 'confirm' => '1'];
        $this->assertSame(2, $delete->execute($ctx, $config)->getOutput()['deleted']);
        $this->assertNull($this->target('workflow-old'));
        $this->assertSame('skipped', $delete->execute($ctx, $config)->getStatus());
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testTheAddressOfAProductIsRefused(): void
    {
        $page = $this->resolve(UrlFinderInterface::class)
            ->findOneByData(['entity_type' => 'product', 'store_id' => 1, 'redirect_type' => 0]);
        $config = ['from' => $page->getRequestPath(), 'to' => 'elsewhere', 'replace' => '1'];

        $result = $this->resolve(CreateRedirect::class)->execute($this->buildContext(1), $config);

        $this->assertTrue($result->isFailure());
        $this->assertSame($page->getTargetPath(), $this->target($page->getRequestPath()));
    }

    private function target(string $path): ?string
    {
        $rewrite = $this->resolve(UrlFinderInterface::class)
            ->findOneByData(['request_path' => $path, 'store_id' => 1]);
        return $rewrite?->getTargetPath();
    }
}
