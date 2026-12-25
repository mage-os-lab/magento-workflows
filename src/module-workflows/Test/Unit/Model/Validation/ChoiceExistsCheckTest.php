<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Option\AbstractOptionSource;
use MageOS\Workflows\Model\Option\OptionSourcePool;
use MageOS\Workflows\Model\Validation\Check\ChoiceExistsCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use PHPUnit\Framework\TestCase;

class ChoiceExistsCheckTest extends TestCase
{
    /** How often the list was read */
    public static int $loads = 0;

    /**
     * @param array<string, mixed> $config
     * @return string[]
     */
    private function check(array $config, bool $enabled = true): array
    {
        $action = new class ('shop.act', 'Create Coupon') extends StubAction {
            public function getConfigForm(): array
            {
                return [
                    ['name' => 'mode', 'type' => 'select', 'default' => 'one', 'options' => [
                        ['value' => 'one', 'label' => 'One'],
                        ['value' => 'other', 'label' => 'Another'],
                    ]],
                    ['name' => 'rule', 'label' => 'Discount', 'type' => 'select', 'depends' => ['mode' => ['one']],
                        'options_search' => ['source' => 'records']],
                    ['name' => 'rules', 'label' => 'Discounts', 'type' => 'multiselect',
                        'options_search' => ['source' => 'records']],
                    ['name' => 'channel', 'type' => 'select', 'connection' => 'chat',
                        'options_search' => ['source' => 'records']],
                    ['name' => 'extension', 'type' => 'select', 'options_search' => ['source' => 'switched_off']],
                    ['name' => 'store', 'label' => 'Store view', 'type' => 'select', 'options' => [
                        ['value' => 'event', 'label' => 'Where it happened'],
                        ['value' => 1, 'label' => 'Main'],
                    ]],
                ];
            }
        };
        $records = new class extends AbstractOptionSource {
            public function getCode(): string
            {
                return 'records';
            }

            protected function loadOptions(): array
            {
                ChoiceExistsCheckTest::$loads++;
                return [['value' => '4', 'label' => 'Ten percent'], ['value' => 'color', 'label' => 'Color']];
            }
        };
        $definition = ['schema' => 5, 'entry' => 'a', 'steps' => [
            'a' => ['type' => 'action', 'action' => 'shop.act', 'config' => $config, 'next' => null],
        ]];
        return array_map(
            static fn ($message): string => $message->getSeverity() . ' ' . $message->getStepKey() . '.' . $message->getField() . ': '
                . $message->getMessage(),
            (new ChoiceExistsCheck(
                new ActionPool(['shop.act' => $action]),
                new OptionSourcePool(['records' => $records])
            ))->check(
                new ValidationSubject(
                    (string) json_encode($definition),
                    null,
                    'event',
                    'x',
                    'sales_order',
                    null,
                    $enabled
                ),
                new ValidationContext()
            )
        );
    }

    public function testSaysWhatThisShopDoesntHave(): void
    {
        $text = '"%s": what was chosen (%s) doesn\'t exist in this shop. Choose something else.';
        $this->assertSame(['error a.rule: ' . sprintf($text, 'Discount', '77')], $this->check(['rule' => '77']));
        $this->assertSame(['error a.rules: ' . sprintf($text, 'Discounts', '5')], $this->check(['rules' => '4, 5']));
        $this->assertSame(['error a.rules: ' . sprintf($text, 'Discounts', '5')], $this->check(['rules' => [4, 5]]));
        $this->assertSame(['error a.store: ' . sprintf($text, 'Store view', '3')], $this->check(['store' => 3]));
        // Whether a code still works is only known by the step
        $this->assertSame(['warning a.rule: ' . sprintf($text, 'Discount', 'size')], $this->check(['rule' => 'size']));
        $this->assertSame(['warning a.store: ' . sprintf($text, 'Store view', 'gone')], $this->check(['store' => 'gone']));
    }

    public function testLeavesEverythingElseAlone(): void
    {
        foreach ([
            ['rule' => '4', 'rules' => '4,color', 'store' => '1'],
            ['rule' => '', 'rules' => '', 'store' => 'event'],
            ['rule' => '{{ steps.x.rule_id }}'],
            ['mode' => 'other', 'rule' => '77'],
            ['channel' => 'chat/C1', 'extension' => '9'],
            ['store' => 'EVENT'],
        ] as $config) {
            $this->assertSame([], $this->check($config));
        }
        $this->assertSame([], $this->check(['rule' => '77'], false));
    }

    public function testReadsALongListOnlyOnce(): void
    {
        self::$loads = 0;
        $this->assertSame([], $this->check(['rule' => '4', 'rules' => '4,color']));
        $this->assertSame(1, self::$loads);
    }
}
