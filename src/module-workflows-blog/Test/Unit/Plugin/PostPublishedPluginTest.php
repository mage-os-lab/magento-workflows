<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsBlog\Test\Unit\Plugin;

use MageOS\Blog\Model\Post;
use MageOS\WorkflowsBlog\Plugin\PostPublishedPlugin;
use MageOS\WorkflowsBlog\Test\Unit\Stub\FakePostData;
use MageOS\WorkflowsBlog\Test\Unit\Stub\FakePostRepository;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class PostPublishedPluginTest extends TestCase
{
    /**
     * @param int|null $before status of the stored post, null for a new one
     * @return string[] the published events
     */
    private function save(?int $before, int $after): array
    {
        $publisher = new RecordingEventPublisher();
        $post = new class ($before, $after) extends Post {
            public function __construct(?int $before, int $after)
            {
                $this->_data = ['post_id' => $before === null ? null : 5, 'status' => $after];
                $this->_origData = $before === null ? null : ['status' => (string) $before];
            }
        };
        (new PostPublishedPlugin($publisher, new FakePostData()))->aroundSave(
            new FakePostRepository(),
            static fn (Post $post): Post => $post->setData('post_id', 5),
            $post
        );
        foreach ($publisher->published as $event) {
            $this->assertSame(['entity_id' => 5, 'store_id' => 2], $event['data']);
        }
        return array_column($publisher->published, 'event');
    }

    public function testAPostThatGoesOnlineIsAnnounced(): void
    {
        foreach ([null, 0, 1, 3] as $before) {
            $this->assertSame(['blog.post_published'], $this->save($before, 2));
        }
    }

    public function testOtherChangesAreNot(): void
    {
        foreach ([[null, 0], [null, 1], [0, 1], [2, 2], [2, 3]] as [$before, $after]) {
            $this->assertSame([], $this->save($before, $after));
        }
    }
}
