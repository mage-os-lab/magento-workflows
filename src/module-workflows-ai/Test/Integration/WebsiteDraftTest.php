<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsAi\Test\Integration;

use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Module\Manager;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\WorkflowsAi\Model\Provider;
use MageOS\WorkflowsAi\Test\Unit\Stub\ProviderStub;

/**
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class WebsiteDraftTest extends AbstractBackendController
{
    /** @var string */
    protected $uri = 'backend/mageos_workflows_ai/workflow/draft';

    /** @var string */
    protected $resource = 'MageOS_Workflows::manage';

    /** @var string */
    protected $httpMethod = 'POST';

    public function testAnUnselectedWebsiteCannotBePresentedAsAConnectedMarketplace(): void
    {
        if (!$this->_objectManager->get(Manager::class)->isEnabled('MageOS_WorkflowsCatalog')) {
            self::markTestSkipped('Catalog workflows are not installed.');
        }
        $provider = new ProviderStub([json_encode([
            'name' => 'Publish to the external marketplace',
            'summary' => 'All listings are now published externally.',
            'trigger' => ['type' => 'event', 'ref' => 'catalog.product.created', 'record' => 'catalog_product'],
            'entry' => 'publish',
            'steps' => ['publish' => [
                'type' => 'action', 'action' => 'product.assign_websites', 'title' => 'Publish externally',
                'config' => ['mode' => 'add', 'target' => 'product'], 'next' => null,
            ]],
        ], JSON_THROW_ON_ERROR)]);
        $this->_objectManager->addSharedInstance($provider, Provider::class);
        $this->getRequest()->setMethod('POST')->setPostValue([
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'prompt' => 'List new products. I will choose the website later.',
        ]);
        $this->dispatch($this->uri);
        $answer = json_decode((string) $this->getResponse()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($answer['ok'], $answer['error'] ?? '');
        self::assertStringContainsString('no matching connector', $provider->requests[0]['instructions']);
        self::assertSame('Set Product Websites', $answer['workflow']['name']);
        self::assertStringContainsString('requires a connector', $answer['summary']);
        self::assertStringNotContainsString('externally', $answer['workflow']['definition']);
        self::assertNotEmpty($answer['messages']);
    }

    public function testTheAssistantMustChooseBetweenTheParentAndTheVariant(): void
    {
        if (!$this->_objectManager->get(Manager::class)->isEnabled('MageOS_WorkflowsCatalog')) {
            self::markTestSkipped('Catalog workflows are not installed.');
        }
        $reply = [
            'name' => 'Unlist the removed size',
            'summary' => 'Remove the variant from this website.',
            'trigger' => ['type' => 'event', 'ref' => 'catalog.product.variant_removed', 'record' => 'catalog_product'],
            'entry' => 'unlist',
            'steps' => ['unlist' => [
                'type' => 'action', 'action' => 'product.assign_websites',
                'config' => ['mode' => 'remove', 'website_ids' => '1'], 'next' => null,
            ]],
        ];
        $ambiguous = json_encode($reply, JSON_THROW_ON_ERROR);
        $reply['steps']['unlist']['config']['target'] = 'variant';
        $provider = new ProviderStub([$ambiguous, json_encode($reply, JSON_THROW_ON_ERROR)]);
        $this->_objectManager->addSharedInstance($provider, Provider::class);
        $this->getRequest()->setMethod('POST')->setPostValue([
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'prompt' => 'When a size is removed, unpublish just that variant on the main website.',
        ]);
        $this->dispatch($this->uri);
        $answer = json_decode((string) $this->getResponse()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($answer['ok'], $answer['error'] ?? '');
        self::assertCount(2, $provider->requests);
        self::assertStringContainsString('Do not change status', $provider->requests[0]['instructions']);
        self::assertStringContainsString('Specify target explicitly', json_encode($provider->requests[1]['messages']));
        $definition = json_decode($answer['workflow']['definition'], true, 512, JSON_THROW_ON_ERROR);
        self::assertEquals($reply['steps']['unlist']['config'], $definition['steps']['unlist']['config']);
    }
}
