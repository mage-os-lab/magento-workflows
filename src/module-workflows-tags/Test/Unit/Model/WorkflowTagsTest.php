<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Test\Unit\Model;

use MageOS\Tags\Model\TagNames;
use MageOS\WorkflowsTags\Model\WorkflowTags;
use PHPUnit\Framework\TestCase;

class WorkflowTagsTest extends TestCase
{
    public function testFindsTagsInStepsAndConditions(): void
    {
        $conditions = ['conditions' => [
            ['attribute' => 'tags', 'operator' => '()', 'value' => 'VIP, 2026'],
            ['attribute' => 'status', 'value' => 'not a tag'],
            ['conditions' => [['attribute' => 'trigger.tag', 'operator' => '==', 'value' => 'Deep']]],
        ]];
        $definition = ['steps' => [
            'a' => ['action' => 'order.add_tags', 'config' => ['tags' => 'vip,Gift wrap, ']],
            'b' => ['type' => 'branch', 'conditions' => json_encode($conditions)],
            'c' => ['action' => 'order.add_comment', 'config' => ['comment' => '{"tags": broken']],
        ]];
        $finder = new WorkflowTags(new TagNames());

        $this->assertSame(
            ['vip' => 'vip', 'gift wrap' => 'Gift wrap', 2026 => '2026', 'deep' => 'Deep'],
            $finder->find((string) json_encode($definition))
        );
        $this->assertSame(['VIP', '2026', 'Deep'], array_values($finder->find((string) json_encode($conditions))));
        $this->assertSame([], $finder->find(''));
    }
}
