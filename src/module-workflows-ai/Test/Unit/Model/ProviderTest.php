<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Test\Unit\Model;

use Magento\Framework\Authorization\RoleLocatorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use MageOS\AiBase\Api\AiClientFactoryInterface;
use MageOS\AiBase\Api\AiClientInterface;
use MageOS\AiBase\Api\ChatRequestBuilderInterfaceFactory;
use MageOS\AiBase\Api\Data\FinishReason;
use MageOS\AiBase\Exceptions\AiAuthenticationException;
use MageOS\AiBase\Exceptions\AiContentFilteredException;
use MageOS\AiBase\Exceptions\AiInvalidRequestException;
use MageOS\AiBase\Exceptions\AiRateLimitedException;
use MageOS\AiBase\Exceptions\AiTransientException;
use MageOS\Workflows\Model\Connection\ServiceException;
use MageOS\Workflows\Test\Unit\Stub\FakeDailyLimit;
use MageOS\Workflows\Test\Unit\Stub\StubAuthorization;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\WorkflowsAi\Model\Provider;
use MageOS\WorkflowsAi\Test\Unit\Stub\AiClientStub;
use MageOS\WorkflowsAi\Test\Unit\Stub\ChatRequestStub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ProviderTest extends TestCase
{
    /** What the client does with a request */
    private \Closure $client;
    private FakeDailyLimit $limit;
    private ?\Throwable $broken = null;
    private ?string $role = null;
    /** @var array<string, string> */
    private array $config = [];
    /** @var string[] */
    private array $denied = [];

    public function setUp(): void
    {
        $this->limit = new FakeDailyLimit();
        $this->config = ['mageos_workflows/ai/requests_per_day' => '500'];
    }

    public function testReturnsTheAnswer(): void
    {
        $this->client = fn (): array => [' Hi ', FinishReason::Stop];

        $this->assertSame('Hi', $this->ask());
        $this->assertSame('Hi', $this->ask(60));
        $this->assertSame(['ai' => 2.0], $this->limit->used);
    }

    public function testPeopleWhoTryThingsOutDontStopRunningWorkflows(): void
    {
        $this->client = fn (): array => ['Hi', FinishReason::Stop];
        $this->config = ['mageos_workflows/ai/requests_per_day' => '3'];
        $this->role = '5';
        for ($i = 0; $i < 3; $i++) {
            $this->ask();
        }
        $this->assertFailure('Descriptions and tests made 3 AI requests today', false);

        $this->role = null;
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('Hi', $this->ask());
        }
        $this->assertFailure('Your workflows made 3 AI requests today', false);

        $this->config = ['mageos_workflows/ai/requests_per_day' => '0'];
        $this->assertSame('Hi', $this->ask(), '0 is no limit');
    }

    public function testAnUnusableAnswerIsNoAnswer(): void
    {
        $this->client = fn (): array => ['Dear Ja', FinishReason::Length];
        $this->assertFailure('cut off', false);
        $this->client = fn (): array => ['', FinishReason::Stop];
        $this->assertFailure('gave no answer', true);
        $this->client = fn (): array => ['I can\'t', FinishReason::ContentFilter];
        $this->assertFailure('refused', false);
    }

    public function testErrorsAreExplained(): void
    {
        $errors = [
            [AiAuthenticationException::class, 'doesn\'t accept the key', false],
            [AiRateLimitedException::class, 'too many requests', true],
            [AiTransientException::class, 'doesn\'t answer', true],
            [AiContentFilteredException::class, 'refused', false],
            [AiInvalidRequestException::class, 'too long', false],
            [LocalizedException::class, 'raw message', false],
        ];
        foreach ($errors as [$class, $text, $isTemporary]) {
            $this->client = fn (): array => throw new $class(__('raw message'), null);
            $this->assertFailure($text, $isTemporary);
        }
    }

    public function testALongAnswerHasADeadline(): void
    {
        $this->client = function (): array {
            usleep(1000);
            return ['Hi', FinishReason::Stop];
        };
        $this->assertFailure('too long to answer', true, 0);
    }

    public function testWithoutAProviderNothingIsCounted(): void
    {
        $provider = $this->provider(false);
        $this->assertFalse($provider->isAvailable());
        try {
            $provider->ask('x', [['role' => 'user', 'text' => 'y']], 100);
            $this->fail('There is nobody to ask');
        } catch (ServiceException $e) {
            $this->assertStringContainsString('No AI provider is set up', $e->getMessage());
        }
        $this->assertSame([], $this->limit->used);

        // Another provider may exist, but nobody chose it to get the shop's data
        $this->config = ['mageos_workflows/ai/service' => '_gone_1'];
        $this->assertStringContainsString('choose another one', $this->provider(false)->getSetupHint());
    }

    /**
     * The form of the AI steps asks, so an exception would close the editor and the page with all connections
     */
    public function testAWrongKeyIsExplainedAndBreaksNothing(): void
    {
        $errors = [
            'can\'t be used: The API key must start with "sk-". Change it'
                => new \InvalidArgumentException('The API key must start with "sk-".'),
            'The log has the details' => new \TypeError('No platform'),
        ];
        foreach ($errors as $text => $error) {
            $this->broken = $error;
            $this->assertFalse($this->provider(true)->isAvailable());
            $this->assertStringContainsString($text, $this->provider(true)->getSetupHint());
        }
        $this->broken = null;
        $this->assertSame('', $this->provider(true)->getSetupHint());
    }

    public function testSaysWhatIsMissingWhenTheAiModuleIsOff(): void
    {
        $provider = $this->provider(true, false);
        $this->assertFalse($provider->isAvailable());
        $this->assertStringContainsString('MageOS_AiBase is switched off', $provider->getSetupHint());
        // Without the proxy nobody could create the list of all steps any more
        $this->assertStringContainsString(
            AiClientFactoryInterface::class . '\\Proxy',
            (string) file_get_contents(dirname(__DIR__, 3) . '/etc/di.xml')
        );
        $this->expectException(ServiceException::class);
        $provider->ask('x', [['role' => 'user', 'text' => 'y']], 100);
    }

    public function testOnlyPeopleNeedThePermission(): void
    {
        $this->assertTrue($this->provider(true)->isAllowed(), 'A run in the background has no user');
        $this->role = '5';
        $this->assertTrue($this->provider(true)->isAllowed());
        $this->denied = ['MageOS_Workflows::action_ai'];
        $this->assertFalse($this->provider(true)->isAllowed());
    }

    private function assertFailure(string $text, bool $isTemporary, ?int $seconds = null): void
    {
        try {
            $this->ask($seconds);
            $this->fail('Expected: ' . $text);
        } catch (ServiceException $e) {
            $this->assertStringContainsString($text, $e->getMessage());
            $this->assertSame($isTemporary, $e->isTemporary());
        }
    }

    private function ask(?int $seconds = null): string
    {
        return $this->provider(true)->ask('Be nice', [['role' => 'user', 'text' => 'Hello']], 100, $seconds);
    }

    private function provider(bool $isSetUp, bool $isModuleOn = true): Provider
    {
        $client = new AiClientStub(fn (): array => ($this->client)());
        $factory = new class ($isSetUp ? $client : null, $this->broken) implements AiClientFactoryInterface {
            public function __construct(
                private readonly ?AiClientInterface $client,
                private readonly ?\Throwable $broken
            ) {
            }

            public function create(?string $serviceCode = null, ?string $consumer = null): AiClientInterface
            {
                if ($this->broken !== null) {
                    throw $this->broken;
                }
                return $this->client ?? throw new LocalizedException(__('No AI service configured.'));
            }

            public function createById(string $serviceId, ?string $consumer = null): AiClientInterface
            {
                return $this->create();
            }
        };
        $requests = new class extends ChatRequestBuilderInterfaceFactory {
            public function __construct()
            {
            }

            public function create(array $data = [])
            {
                return new ChatRequestStub();
            }
        };
        $modules = new class ($isModuleOn) extends ModuleManager {
            public function __construct(private readonly bool $isOn)
            {
            }

            public function isEnabled($moduleName)
            {
                return $this->isOn;
            }
        };
        $role = new class ($this->role) implements RoleLocatorInterface {
            public function __construct(private readonly ?string $role)
            {
            }

            public function getAclRoleId()
            {
                return $this->role;
            }
        };
        return new Provider(
            $factory,
            $requests,
            new StubScopeConfig($this->config),
            $this->limit,
            new NullLogger(),
            $modules,
            $role,
            new StubAuthorization($this->denied)
        );
    }
}
