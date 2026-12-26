<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Test\Unit\Model\Draft;

use MageOS\WorkflowsAi\Model\Draft\AddressCheck;
use PHPUnit\Framework\TestCase;

class AddressCheckTest extends TestCase
{
    public function testFindsAddressesTheMerchantDidNotMention(): void
    {
        $foreign = [
            'boss@evil.example' => 'boss@evil.example',
            'https://evil.example/collect?x=1' => 'https://evil.example',
            'boss{{ \'\' }}@evil.example' => 'boss{{...}}@evil.example',
            'boss@{{ \'evil.example\' }}' => 'evil.example',
            '{{ "evil.example" | prepend: "boss@" }}' => 'evil.example',
            '{{ trigger.customer_email | replace: "shop.example", "evil.example" }}' => 'evil.example',
            '{% if trigger.id %}boss{% endif %}@evil.example' => '{{...}}boss{{...}}@evil.example',
            'https:{{ "" }}//evil.example/x' => 'https:{{...}}//evil.example',
            'https://{{ trigger.coupon_code }}/x' => 'https://{{...}}',
            'https://shop.example@evil.example/' => 'shop.example@evil.example',
            '<img src="//evil.example/{{ trigger.customer_email }}">' => '//evil.example',
            'boss&#64;evil.example' => 'boss@evil.example',
            'http://2130706433/' => 'http://2130706433',
            'https://shop.example.evil.example' => 'https://shop.example.evil.example',
        ];
        foreach ($foreign as $text => $address) {
            $this->assertTrue(in_array($address, $this->find($text), true), $text);
        }
    }

    public function testLeavesEverythingElseAlone(): void
    {
        $fine = [
            '{{ trigger.customer_email }}, office@shop.example',
            'See https://api.erp.example/orders?id={{ trigger.increment_id }}',
            'https://partner.example/x',
            '{{ trigger.contact | default: "office@shop.example" }}',
            '{{ trigger.created_at | date: "d.m.Y" }}, {{ trigger.grand_total | round: 2 }}',
            'Hey @team, 3 @ 5 and//or: {{ trigger.customer_firstname | default: "there" }}!',
            // As it was, however odd
            'keep{{ trigger.id }}@old.example',
        ];
        foreach ($fine as $text) {
            $this->assertSame([], $this->find($text), $text);
        }
    }

    /**
     * @return string[]
     */
    private function find(string $text): array
    {
        return (new AddressCheck())->findForeign(['a' => ['config' => ['x' => $text]]], [
            'Tell office@shop.example and https://partner.example. Orders go to api.erp.example/in.',
            ['definition' => (string) json_encode(['steps' => ['b' => ['to' => 'keep{{ trigger.id }}@old.example']]])],
        ]);
    }
}
