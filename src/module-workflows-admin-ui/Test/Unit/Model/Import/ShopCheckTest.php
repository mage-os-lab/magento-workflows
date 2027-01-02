<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Model\Import;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Option\AbstractOptionSource;
use MageOS\Workflows\Model\Option\OptionSourcePool;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\WorkflowsAdminUi\Model\Import\ShopCheck;
use PHPUnit\Framework\TestCase;

/**
 * A workflow of a friend must not write to their address or give away the wrong discount
 */
class ShopCheckTest extends TestCase
{
    public function testTakesOutWhatThisShopDoesNotHave(): void
    {
        ['definition' => $definition, 'points' => $points] = $this->check([
            'gone' => ['type' => 'action', 'action' => 'coupon', 'config' => ['rule' => '77', 'length' => 8]],
            'other' => ['type' => 'action', 'action' => 'coupon', 'config' => ['rule' => 3]],
            'later' => ['type' => 'action', 'action' => 'coupon', 'config' => ['rule' => '{{ steps.a.rule }}']],
            'list' => ['type' => 'action', 'action' => 'categories', 'config' => ['ids' => '3, 9']],
        ], ['gone' => ['title' => 'Create the code']]);

        self::assertSame(['rule' => '', 'length' => 8], $definition['steps']['gone']['config']);
        self::assertSame(['rule' => '3'], $definition['steps']['other']['config']);
        self::assertSame(['rule' => '{{ steps.a.rule }}'], $definition['steps']['later']['config']);
        self::assertSame(['ids' => '3'], $definition['steps']['list']['config']);
        self::assertSame([
            'Choose "Discount" in the step "Create the code": what the file has doesn\'t exist in this shop.',
            'Step "Create Coupon": is Summer the right choice in this shop?',
            'Choose "Categories" in the step "Set Categories": what the file has doesn\'t exist in this shop.',
        ], $points);
    }

    public function testKeepsWhatAnotherServiceKnows(): void
    {
        $steps = ['tell' => ['type' => 'action', 'action' => 'sheet', 'config' => ['sheet' => 'a:b:0']]];
        ['definition' => $definition, 'points' => $points] = $this->check($steps);

        self::assertSame($steps, $definition['steps']);
        self::assertSame(['Step "Add Row": is "Sheet" right for this shop?'], $points);
    }

    public function testKeepsWhatItCannotCheck(): void
    {
        $steps = [
            'hint' => ['type' => 'action', 'action' => 'slack', 'config' => ['channel' => 'C123']],
            'unknown' => ['type' => 'action', 'action' => 'not.installed', 'config' => ['rule' => '77']],
            'stop' => ['type' => 'stop'],
        ];

        self::assertSame(['definition' => ['steps' => $steps, 'ui' => ['nodes' => []]], 'points' => []], $this->check($steps));
    }

    public function testListsTheAddresses(): void
    {
        $points = $this->check([
            'mail' => ['type' => 'action', 'action' => 'mail', 'config' => [
                'to' => 'ben@friend.example, {{ trigger.customer_email }}',
                'body' => 'Go to https://friend.example/cart. Or https://shop.test/cart. Ask ben@friend.example.',
            ]],
            'ask' => ['type' => 'approval', 'config' => ['title' => 'OK?', 'notify_emails' => ['boss@friend.example']]],
        ])['points'];

        self::assertSame([
            'Step "Send Email": is ben@friend.example right for this shop?',
            'Step "Send Email": is https://friend.example/cart right for this shop?',
            'Step "Ask for approval": is boss@friend.example right for this shop?',
        ], $points);
    }

    /**
     * @param array<string, mixed> $steps
     * @param array<string, mixed> $nodes
     * @return array{definition: array<string, mixed>, points: string[]}
     */
    private function check(array $steps, array $nodes = []): array
    {
        $choice = static fn (string $name, string $label, string $source, string $type = 'select'): array => [
            'name' => $name, 'label' => $label, 'type' => $type, 'options_search' => ['source' => $source],
        ];
        $url = new class extends StubBackendUrl {
            public function getBaseUrl($params = [])
            {
                return 'https://shop.test/';
            }
        };

        return (new ShopCheck(
            new ActionPool([
                'coupon' => new StubAction('coupon', 'Create Coupon', null, [], [$choice('rule', 'Discount', 'rules')]),
                'categories' => new StubAction('categories', 'Set Categories', null, [], [
                    $choice('ids', 'Categories', 'categories', 'multiselect'),
                ]),
                'slack' => new StubAction('slack', 'Slack', null, [], [$choice('channel', 'Channel', 'channels')]),
                'sheet' => new StubAction('sheet', 'Add Row', null, [], [
                    $choice('sheet', 'Sheet', 'rules') + ['connection' => 'google'],
                ]),
                'mail' => new StubAction('mail', 'Send Email'),
            ]),
            new OptionSourcePool([
                'rules' => $this->source(['3' => 'Summer']),
                'categories' => $this->source(['3' => 'Bags']),
                'channels' => $this->source(['' => 'Connect Slack first']),
            ]),
            $url
        ))->check(['steps' => $steps, 'ui' => ['nodes' => $nodes]]);
    }

    /**
     * @param array<int|string, string> $options
     */
    private function source(array $options): AbstractOptionSource
    {
        return new class ($options) extends AbstractOptionSource {
            /**
             * @param array<int|string, string> $options
             */
            public function __construct(private readonly array $options)
            {
            }

            public function getCode(): string
            {
                return 'test';
            }

            protected function loadOptions(): array
            {
                return array_map(
                    static fn (int|string $value, string $label): array => ['value' => (string) $value, 'label' => $label],
                    array_keys($this->options),
                    $this->options
                );
            }
        };
    }
}
