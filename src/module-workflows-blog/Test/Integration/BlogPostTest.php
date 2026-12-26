<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsBlog\Test\Integration;

use MageOS\Blog\Api\Data\PostInterface;
use MageOS\Blog\Api\PostRepositoryInterface;
use MageOS\Blog\Cron\PublishScheduledPosts;
use MageOS\Blog\Model\BlogPostStatus;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * A blog post goes online
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class BlogPostTest extends TestCase
{
    use RunsWorkflows;

    protected function setUp(): void
    {
        $this->needsModule('MageOS_Blog');
        $this->holdQueue();
    }

    /**
     * @magentoConfigFixture current_store mageos_blog/general/enabled 1
     */
    public function testAPlannedPostStartsTheWorkflowOnItsDateAndOnlyOnce(): void
    {
        $id = $this->workflow('blog.post_published', 'blog_post', [
            ['flow.log', ['message' => '{{ trigger.title }}, {{ trigger.status }}: {{ trigger.url }}']],
        ]);
        $post = $this->save(['title' => 'Draft', 'status' => BlogPostStatus::Draft]);
        $post->setTitle('Spring tips')->setStatus(BlogPostStatus::Scheduled->value)
            ->setPublishDate(gmdate('Y-m-d H:i:s', time() - 60));
        $this->posts()->save($post);
        $this->work();
        self::assertSame([], $this->runs($id));

        $this->om()->get(PublishScheduledPosts::class)->execute();
        $this->work();
        $run = $this->onlyRun($id);
        self::assertSame([(int) $post->getPostId(), 'complete'], [$run['entity'], $run['status']]);
        self::assertMatchesRegularExpression(
            '~^Spring tips, Published: http\S+/spring\S*$~',
            $run['output']['message']
        );

        $online = $this->posts()->getById((int) $post->getPostId());
        $this->posts()->save($online->setTitle('Spring tips for you'));
        $this->work();
        self::assertCount(1, $this->runs($id), 'A change of a post that is online is not news');
    }

    public function testPostsForANewsletterAreFoundByCondition(): void
    {
        $this->save(['title' => 'Old', 'status' => BlogPostStatus::Archived]);
        $this->save(['title' => 'One', 'status' => BlogPostStatus::Published]);
        $id = $this->workflow('blog.post_published', 'blog_post', [
            ['data.find_blog_posts', [
                'conditions' => (string) json_encode(['aggregator' => 'all', 'conditions' => [
                    ['attribute' => 'status', 'operator' => '==', 'value' => 'published'],
                ]]),
                'sort' => 'title',
                'direction' => 'asc',
            ]],
            ['flow.log', ['message' => '{{ steps.s1.count }}: {{ steps.s1.items | lines: "[title]" }}']],
        ]);
        $this->save(['title' => 'Two', 'status' => BlogPostStatus::Published]);
        $this->work();

        $run = $this->onlyRun($id);
        self::assertSame('complete', $run['status'], $run['error']);
        self::assertSame("2: One\nTwo", $run['output']['message']);
    }

    /**
     * Deleted before the consumer got to it
     */
    public function testAPostThatIsGoneIsNotAnnounced(): void
    {
        $id = $this->workflow('blog.post_published', 'blog_post', [['flow.log', ['message' => 'Read this']]]);
        $post = $this->save(['title' => 'Oops', 'status' => BlogPostStatus::Published]);
        $this->posts()->deleteById((int) $post->getPostId());
        $this->work();

        self::assertSame(['skipped', ['skipped']], [$this->onlyRun($id)['status'], $this->onlyRun($id)['steps']]);
    }

    /**
     * @param array{title: string, status: BlogPostStatus} $data
     */
    private function save(array $data): PostInterface
    {
        $post = $this->om()->create(PostInterface::class)
            ->setTitle($data['title'])
            ->setUrlKey('spring-' . uniqid())
            ->setStatus($data['status']->value)
            ->setStoreIds([1]);
        return $this->posts()->save($post);
    }

    private function posts(): PostRepositoryInterface
    {
        return $this->om()->get(PostRepositoryInterface::class);
    }
}
