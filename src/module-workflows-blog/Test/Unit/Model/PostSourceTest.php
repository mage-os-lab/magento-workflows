<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsBlog\Test\Unit\Model;

use MageOS\WorkflowsBlog\Model\PostOptions;
use MageOS\WorkflowsBlog\Model\Search\PostSource;
use MageOS\WorkflowsBlog\Test\Unit\Stub\FakePostData;
use PHPUnit\Framework\TestCase;

class PostSourceTest extends TestCase
{
    public function testDescribesPostsAndAddsTheirLinks(): void
    {
        $options = (new \ReflectionClass(PostOptions::class))->newInstanceWithoutConstructor();
        $source = new PostSource($options, new FakePostData());
        $fields = $source->getFields();

        $this->assertSame(
            "ELT(main.status + 1, 'draft', 'scheduled', 'published', 'archived')",
            $fields['status']->column
        );
        $this->assertFalse($fields['content']->isInResult);
        $this->assertSame('mageos_blog_post_store', $fields['store_id']->related['table']);
        $this->assertSame(
            [5 => ['url_key' => 'coffee', 'url' => 'https://example.com/store-2/blog/coffee']],
            $source->complete([5 => ['url_key' => 'coffee']])
        );
    }
}
