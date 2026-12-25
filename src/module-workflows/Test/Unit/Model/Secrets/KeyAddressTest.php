<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Secrets;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Secrets\KeyAddress;
use MageOS\Workflows\Model\Text\TextException;
use MageOS\Workflows\Test\Unit\Stub\StubVariableResolver;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

class KeyAddressTest extends TestCase
{
    private const KEY = ['headers' => 'X-Key: {{ secrets.erp }}'];

    public function testTheServerIsFixed(): void
    {
        foreach ([
            'https://example.com',
            'https://example.com/orders/{{ trigger.entity_id }}',
            ' http://example.com:8080?id={{ trigger.entity_id }}',
            'https://example.com/{% if trigger.x %}a{% endif %}',
            '{{ secrets.address }}',
            '{{ secrets.address }}/orders/{{ trigger.entity_id }}',
            'https://{{secrets.server}}/orders/{{ trigger.entity_id }}',
        ] as $url) {
            $this->assertFalse(KeyAddress::isOpen($this->action(), ['url' => $url] + self::KEY), $url);
        }
    }

    public function testAVariableDecidesAboutTheServer(): void
    {
        foreach ([
            '{{ steps.s1.url }}',
            'https://{{ trigger.server }}/orders',
            'https://example.com{{ trigger.path }}',
            'https://example.com:{{ trigger.port }}/',
            'https:/{{ trigger.rest }}',
            'https://example.com\\{{ trigger.rest }}',
            '{% if trigger.x %}https://example.com/{% endif %}',
            '{{ secrets.address }}{{ trigger.path }}',
            '{{ secrets.address | append: trigger.path }}',
        ] as $url) {
            $this->assertTrue(KeyAddress::isOpen($this->action(), ['url' => $url] + self::KEY), $url);
            $this->assertTrue(KeyAddress::isOpen($this->action(), ['url' => $url, 'login' => 'erp']), $url);
        }
    }

    public function testWithoutAStoredKeyEverythingIsAllowed(): void
    {
        $config = ['url' => 'https://{{ trigger.server }}/', 'headers' => 'X-Shop: mine', 'login' => ''];

        $this->assertFalse(KeyAddress::isOpen($this->action(), $config));
    }

    public function testARunChecksItAgain(): void
    {
        $this->expectException(TextException::class);

        (new StubVariableResolver())->resolveActionConfig(
            $this->action(),
            ['url' => 'https://{{ trigger.server }}/'] + self::KEY,
            new ExecutionContext(new WorkflowExecutionStub(), ['server' => 'example.com'])
        );
    }

    private function action(): AbstractAction&ConfigFieldTypesInterface
    {
        return new class extends AbstractAction implements ConfigFieldTypesInterface {
            public function getCode(): string
            {
                return 'call';
            }

            public function getLabel(): string
            {
                return 'Call';
            }

            public function getGroup(): string
            {
                return 'Test';
            }

            public function getConfigForm(): array
            {
                return [['name' => 'login', 'type' => 'secret', 'stores' => 'name']];
            }

            public function getConfigFieldTypes(): array
            {
                return ['url' => self::ADDRESS];
            }

            public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
            {
                return ActionResult::success();
            }
        };
    }
}
