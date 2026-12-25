<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Model\Template;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Phrase\Renderer\Translate as Renderer;
use Magento\Framework\TranslateInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Template\TemplateTexts;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class TemplateTextsTest extends TestCase
{
    private const WORDS = [
        'de_DE' => ['Say hello' => 'Hallo sagen', 'Order 5' => 'Bestellung 5', 'Hello {{ x }}' => 'Hallo {{ x }}'],
        'fr_FR' => ['Say hello' => 'Dire bonjour', 'Order 5' => 'Commande 5', 'Hello {{ x }}' => 'Bonjour {{ x }}'],
    ];

    private \Magento\Framework\Phrase\RendererInterface $renderer;

    protected function setUp(): void
    {
        $connection = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        foreach (self::WORDS as $locale => $words) {
            foreach ($words as $text => $translation) {
                $connection->getConnection()->insert($connection->getTableName('translation'), [
                    'string' => $text,
                    'translate' => $translation,
                    'store_id' => 0,
                    'locale' => $locale,
                    'crc_string' => crc32($text),
                ]);
            }
        }
        $this->renderer = Phrase::getRenderer();
        Phrase::setRenderer(Bootstrap::getObjectManager()->get(Renderer::class));
        $this->speak('en_US');
    }

    protected function tearDown(): void
    {
        $this->speak('en_US');
        Phrase::setRenderer($this->renderer);
    }

    private function speak(string $locale): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->get(CacheInterface::class)->clean(['TRANSLATE']);
        $objectManager->get(ResolverInterface::class)->setLocale($locale);
        $objectManager->get(TranslateInterface::class)->setLocale($locale)->loadData(null, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function translate(): array
    {
        $email = ['type' => 'action', 'action' => 'notify.email'];
        $workflow = Bootstrap::getObjectManager()->get(TemplateTexts::class)->translate([
            'name' => 'Say hello',
            'definition' => ['steps' => [
                'customer' => $email + ['config' => ['to' => '{{ y }}', 'subject' => 'Order 5', 'body' => 'Hello {{ x }}']],
                'team' => $email + ['config' => ['to' => '%param.team%', 'subject' => 'Order 5']],
            ]],
        ]);
        return [
            $workflow['name'],
            $workflow['definition']['steps']['team']['config']['subject'],
            $workflow['definition']['steps']['customer']['config']['subject'],
            $workflow['definition']['steps']['customer']['config']['body'],
        ];
    }

    /**
     * @magentoConfigFixture default_store general/locale/code de_DE
     */
    public function testCustomersReadTheLanguageOfTheShopAndTheTeamItsOwn(): void
    {
        $this->assertSame(['Say hello', 'Order 5', 'Bestellung 5', 'Hallo {{ x }}'], $this->translate());

        $this->speak('fr_FR');
        $this->assertSame(['Dire bonjour', 'Commande 5', 'Bestellung 5', 'Hallo {{ x }}'], $this->translate());
        $this->assertSame('Commande 5', (string) __('Order 5'), 'The admin goes on in its language');
    }

    /**
     * @magentoConfigFixture default_store general/locale/code en_US
     */
    public function testAShopInEnglishKeepsTheTexts(): void
    {
        $this->speak('de_DE');
        $this->assertSame(['Hallo sagen', 'Bestellung 5', 'Order 5', 'Hello {{ x }}'], $this->translate());
    }
}
