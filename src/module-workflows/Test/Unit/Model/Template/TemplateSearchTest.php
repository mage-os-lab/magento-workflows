<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Template;

use MageOS\Workflows\Api\NeedsSetupInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Editor\SearchWords;
use MageOS\Workflows\Model\Template\TemplateNeeds;
use MageOS\Workflows\Model\Template\TemplateSummary;
use MageOS\Workflows\Model\Template\TemplateTexts;
use MageOS\Workflows\Model\Template\TemplateWords;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubAuthorization;
use PHPUnit\Framework\TestCase;

/**
 * What the gallery knows about a template besides its title
 */
class TemplateSearchTest extends TestCase
{
    /**
     * @param array<string, string[]> $requires
     */
    private function template(array $requires): TemplateSummary
    {
        return TemplateSummary::fromTemplateNode(['code' => 'x', 'title' => 'X', 'requires' => $requires]);
    }

    public function testATemplateIsFoundByTheWordsOfItsStepsAndItsStart(): void
    {
        $words = new TemplateWords(new SearchWords(
            ['quote.abandoned' => 'basket, win back'],
            ['marketing.generate_coupon' => 'voucher, discount', 'notify.email' => 'tell me']
        ));

        $this->assertSame('basket, win back, voucher, discount', $words->get($this->template([
            'triggers' => ['quote.abandoned'],
            'actions' => ['marketing.generate_coupon', 'notify.email', 'unknown'],
        ])));
        $this->assertSame('', $words->get($this->template(['actions' => ['notify.email']])));
        $this->assertStringContainsString(
            'once a day',
            $words->get($this->template(['modules' => ['MageOS_WorkflowsScheduler']]))
        );
    }

    public function testSaysWhatIsNotSetUpYet(): void
    {
        $needing = static fn (?array $missing): StubAction => new class ($missing) extends StubAction implements NeedsSetupInterface {
            public function __construct(private readonly ?array $missing)
            {
            }

            public function getMissingSetup(): ?array
            {
                return $this->missing;
            }
        };
        $ai = ['text' => 'Needs an AI provider.', 'path' => 'adminhtml/system_config/edit'];
        $actions = new ActionPool([
            'ai.ask' => $needing($ai + ['resource' => 'AiBase::configuration']),
            'ai.write' => $needing($ai + ['resource' => 'AiBase::configuration']),
            'notify.slack' => $needing(null),
        ]);
        $template = $this->template(['actions' => ['ai.ask', 'ai.write', 'notify.slack', 'gone']]);
        $needs = new TemplateNeeds($actions, new StubAuthorization());

        $this->assertSame([$ai], $needs->get($template));
        $this->assertSame([], $needs->get($this->template([])));

        // Whoever can't open the page isn't sent there
        $needs = new TemplateNeeds($actions, new StubAuthorization(['AiBase::configuration']));
        $this->assertSame(
            [['text' => 'Needs an AI provider. Ask your administrator to set it up.', 'path' => '']],
            $needs->get($template)
        );
    }

    public function testChecksEachConnectionOncePerGalleryAndChecksAgainForTheNextRequest(): void
    {
        $action = new class extends StubAction implements NeedsSetupInterface {
            public int $calls = 0;
            public function getMissingSetup(): ?array
            {
                ++$this->calls;
                return $this->calls === 1 ? null : ['text' => 'Reconnect', 'path' => 'settings', 'resource' => 'edit'];
            }
        };
        $needs = new TemplateNeeds(new ActionPool(['notify.slack' => $action]), new StubAuthorization());
        $templates = [];
        for ($i = 1; $i <= 100; ++$i) {
            $templates[] = TemplateSummary::fromTemplateNode([
                'code' => 'template-' . $i,
                'requires' => ['actions' => ['notify.slack']],
            ]);
        }
        $first = $needs->getForTemplates($templates);
        $this->assertCount(100, $first);
        $this->assertSame([], $first['template-100']);
        $this->assertSame(1, $action->calls);
        $second = $needs->getForTemplates($templates);
        $this->assertSame([['text' => 'Reconnect', 'path' => 'settings']], $second['template-100']);
        $this->assertSame(2, $action->calls);
    }

    public function testFindsTheTextsPeopleRead(): void
    {
        $workflow = [
            'name' => 'Late orders',
            'definition' => [
                'steps' => [
                    's1' => ['type' => 'action', 'action' => 'notify.email', 'config' => [
                        'to' => 'a@example.com', 'subject' => 'Late', 'body' => 'Hello', 'content' => 'text',
                    ]],
                    's2' => ['type' => 'action', 'action' => 'ai.ask', 'config' => ['question' => 'Angry?']],
                    's3' => ['type' => 'approval', 'config' => ['title' => 'Cancel it?', 'instructions' => '']],
                    's4' => ['type' => 'switch', 'cases' => [['key' => 'c1', 'label' => 'Germany']]],
                    's5' => ['type' => 'stop'],
                ],
                'ui' => ['nodes' => ['s1' => ['title' => 'Tell the team']]],
            ],
        ];

        $this->assertSame(
            ['Late orders', 'Late', 'Hello', 'Cancel it?', 'Germany', 'Tell the team'],
            TemplateTexts::collect($workflow)
        );
    }
}
