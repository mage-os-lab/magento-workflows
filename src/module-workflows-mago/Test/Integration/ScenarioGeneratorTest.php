<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Test\Integration;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\WorkflowsAi\Model\Provider;
use MageOS\WorkflowsMago\Model\Assistant;
use MageOS\WorkflowsMago\Model\ScenarioConfig;
use MageOS\WorkflowsMago\Model\ScenarioGenerator;
use MagoAssistant\Mago\Api\Config\RepositoryInterface;
use MagoAssistant\Mago\Service\Ai\Client;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class ScenarioGeneratorTest extends TestCase
{
    private const ORDER = 'MageOS\\WorkflowsSales\\Model\\Rule\\Condition\\Order\\';

    public function testTheAssistantChoosesPositionsAndTheShopChecksBothOutcomes(): void
    {
        $service = $this->generator('{"match":[2],"miss":[1]}');
        $pair = $service->generate('sales_order', $this->conditions());
        self::assertSame(['grand_total' => '537.22'], $pair['match']);
        self::assertSame(['grand_total' => '537.21'], $pair['miss']);
        self::assertArrayHasKey('grand_total', $pair['labels']);
    }

    public function testAWellFormedButReversedAnswerIsNotOfferedToTheMerchant(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('both outcomes');
        $this->generator('{"match":[1],"miss":[2]}')->generate('sales_order', $this->conditions());
    }

    public function testDoNotRelayProviderErrorsOrTurnThemIntoTestValues(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Try again or test manually');
        $this->generator(null)->generate('sales_order', $this->conditions());
    }

    public function testARestrictedRecordTypeCostsNothing(): void
    {
        $access = $this->createMock(RecordAccess::class);
        $access->expects(self::once())->method('assertAllowed')->with('sales_order')
            ->willThrowException(new AuthorizationException(__('Restricted')));
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('chat');
        $provider = $this->createMock(Provider::class);
        $provider->expects(self::never())->method('reserveRequest');
        $generator = Bootstrap::getObjectManager()->create(ScenarioGenerator::class, [
            'records' => $access,
            'client' => $client,
            'provider' => $provider,
        ]);
        $this->expectException(AuthorizationException::class);
        $generator->generate('sales_order', $this->conditions());
    }

    public function testEndpointRequiresTheSkillAndEachPermissionEvenWhenChatIsEnabled(): void
    {
        $config = $this->createStub(RepositoryInterface::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('getAssistantName')->willReturn('Shop helper');
        $assistant = $this->createStub(Assistant::class);
        $assistant->method('isConfigured')->willReturn(true);
        $assistant->method('hasSkill')->willReturn(false, true, true);
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturn('/generate');
        $deny = '';
        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(static function ($resource) use (&$deny) {
            return $resource !== $deny;
        });
        $endpoint = new ScenarioConfig($auth, $config, $assistant, $url);
        self::assertSame([], $endpoint->getConfig());
        self::assertSame('/generate', $endpoint->getConfig()['endpoints']['testCases']);
        self::assertSame('Shop helper', $endpoint->getConfig()['notices']['testAssistant']);
        foreach ([
            'MageOS_Workflows::view', 'MageOS_Workflows::manage', 'MageOS_Workflows::dry_run',
            'MageOS_Workflows::action_ai', 'MagoAssistant_Mago::assistant_read',
        ] as $deny) {
            self::assertSame([], $endpoint->getConfig());
        }
    }

    private function conditions(): string
    {
        return json_encode([
            'type' => self::ORDER . 'Combine',
            'aggregator' => 'all',
            'value' => '1',
            'conditions' => [[
                'type' => self::ORDER . 'Attribute',
                'attribute' => 'grand_total',
                'operator' => '>',
                'value' => '537.21',
            ]],
        ], JSON_THROW_ON_ERROR);
    }

    private function generator(?string $response): ScenarioGenerator
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('chat')->willReturnCallback(
            static function ($service, array $messages, array $tools) use ($response) {
                self::assertSame([], $tools);
                self::assertCount(2, $messages);
                self::assertSame('{"choices":[3],"rule":{"all":[[0,">",1]],"expected":true}}', $messages[1]['content']);
                self::assertStringNotContainsString('537.21', $messages[0]['content']);
                if ($response === null) {
                    throw new \RuntimeException('Do not relay provider details');
                }
                return ['content' => $response, 'tool_calls' => [], 'usage' => []];
            }
        );
        $provider = $this->createMock(Provider::class);
        $provider->expects(self::once())->method('reserveRequest');
        return Bootstrap::getObjectManager()->create(ScenarioGenerator::class, [
            'client' => $client,
            'provider' => $provider,
        ]);
    }
}
