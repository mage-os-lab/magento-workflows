<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Test\Integration\Model;

use Magento\Framework\AuthorizationInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Template\TemplateNeeds;
use MageOS\WorkflowsCanvas\Model\TemplateSetup;
use PHPUnit\Framework\TestCase;

/**
 * Whoever searches for a start finds the ready-made workflows for it.
 *
 * @magentoAppArea adminhtml
 */
class TemplateListTest extends TestCase
{
    public function testListsWhatTheGalleryHasWithItsStarts(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $everything = $this->createStub(AuthorizationInterface::class);
        $everything->method('isAllowed')->willReturn(true);
        $setup = $objectManager->create(TemplateSetup::class, [
            'templateNeeds' => $objectManager->create(TemplateNeeds::class, ['authorization' => $everything]),
        ]);
        $templates = array_column($setup->getList(), null, 'code');

        self::assertSame(['quote.abandoned'], $templates['abandoned-cart-recovery-coupon']['triggers']);
        self::assertNotSame('', $templates['abandoned-cart-recovery-coupon']['title']);
        self::assertStringContainsString('basket', $templates['abandoned-cart-recovery-coupon']['words']);
        self::assertStringContainsString('discount', $templates['birthday-coupon']['words']);
        self::assertStringContainsString('once a day', $templates['orders-on-hold-reminder']['words']);
        self::assertSame([], $templates['orders-on-hold-reminder']['needs']);
        $nobody = array_column($objectManager->create(TemplateSetup::class)->getList(), null, 'code');
        foreach (['ai-flag-angry-reviews' => 'system_config', 'slack-large-orders' => 'connection'] as $code => $page) {
            if (isset($templates[$code])) {
                self::assertStringContainsString($page, $templates[$code]['needs'][0]['url'], 'It is not set up here');
                self::assertSame($templates[$code]['needs'], $setup->get($code)['needs']);
                self::assertSame('', $nobody[$code]['needs'][0]['url'], 'Nobody is signed in');
            }
        }
        foreach ($templates as $code => $template) {
            self::assertNotNull($setup->get((string) $code), $template['title'] . ' can be opened');
        }
    }
}
