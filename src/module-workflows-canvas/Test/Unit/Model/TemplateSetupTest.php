<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Test\Unit\Model;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\DataObject;
use Magento\Framework\Locale\ResolverInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Editor\SearchWords;
use MageOS\Workflows\Model\Template\CompatibilityChecker;
use MageOS\Workflows\Model\Template\CompatibilityReason;
use MageOS\Workflows\Model\Template\CompatibilityResult;
use MageOS\Workflows\Model\Template\TemplateNeeds;
use MageOS\Workflows\Model\Template\TemplateSourceInterface;
use MageOS\Workflows\Model\Template\TemplateSummary;
use MageOS\Workflows\Model\Template\TemplateWords;
use MageOS\Workflows\Test\Unit\Stub\StubAuthorization;
use MageOS\WorkflowsCanvas\Model\TemplateSetup;
use PHPUnit\Framework\TestCase;

class TemplateSetupTest extends TestCase
{
    public function testOnlyTemplatesThatWorkHereAreOffered(): void
    {
        $source = new class implements TemplateSourceInterface {
            public function list(): array
            {
                return array_map(
                    static fn (string $code): TemplateSummary => TemplateSummary::fromTemplateNode([
                        'code' => $code,
                        'title' => ['en_US' => 'Hold', 'de_DE' => 'Halten'],
                        'description' => 'Holds it.',
                        'requires' => ['triggers' => ['sales.order.created']],
                    ]),
                    ['hold', 'broken']
                );
            }

            public function get(string $code): string
            {
                return '';
            }

            public function has(string $code): bool
            {
                return true;
            }
        };
        $checker = new class extends CompatibilityChecker {
            public function __construct()
            {
            }

            public function check(TemplateSummary $summary, ?string $locale = null): CompatibilityResult
            {
                return new CompatibilityResult(
                    $summary->getCode() === 'hold' ? [] : [new CompatibilityReason('module', __('Missing'))]
                );
            }
        };
        $locale = new class implements ResolverInterface {
            public function getDefaultLocalePath()
            {
                return '';
            }

            public function setDefaultLocale($locale)
            {
                return $this;
            }

            public function getDefaultLocale()
            {
                return 'en_US';
            }

            public function setLocale($locale = null)
            {
                return $this;
            }

            public function getLocale()
            {
                return 'de_DE';
            }

            public function emulate($scopeId)
            {
                return null;
            }

            public function revert()
            {
                return null;
            }
        };
        $setup = (new \ReflectionClass(TemplateSetup::class))->newInstanceWithoutConstructor();
        $parts = [
            'templateSource' => $source,
            'compatibilityChecker' => $checker,
            'localeResolver' => $locale,
            'templateWords' => new TemplateWords(new SearchWords(['sales.order.created' => 'purchase'])),
            'templateNeeds' => new TemplateNeeds(new ActionPool(), new StubAuthorization()),
        ];
        foreach ($parts as $name => $value) {
            (new \ReflectionProperty($setup, $name))->setValue($setup, $value);
        }

        $this->assertSame(
            [[
                'code' => 'hold',
                'title' => 'Halten',
                'description' => 'Holds it.',
                'words' => 'purchase',
                'needs' => [],
                'triggers' => ['sales.order.created'],
            ]],
            $setup->getList()
        );
    }

    public function testOnlyTheFirstQuestionForAnAddressSuggestsYourOwn(): void
    {
        $setup = (new \ReflectionClass(TemplateSetup::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($setup, 'authSession'))->setValue($setup, new class extends Session {
            public function __construct()
            {
            }

            public function getUser()
            {
                return new DataObject(['email' => 'mia@example.com']);
            }
        });
        $suggest = new \ReflectionMethod($setup, 'suggestOwnAddress');
        $email = ['type' => 'email', 'default' => ''];

        $this->assertSame(
            ['', 'mia@example.com', ''],
            array_column($suggest->invoke($setup, [['type' => 'text', 'default' => ''], $email, $email]), 'default')
        );
    }

    public function testTheEditorLearnsWhichKindOfAnswerAQuestionNeeds(): void
    {
        // A question of these kinds needs nothing from the shop
        $setup = (new \ReflectionClass(TemplateSetup::class))->newInstanceWithoutConstructor();
        $toField = new \ReflectionMethod($setup, 'toField');
        $types = [];
        foreach (['email', 'url', 'number', 'duration', 'secret', 'string'] as $type) {
            $question = ['key' => 'q', 'type' => $type, 'label' => 'Question', 'default' => 'x'];
            $types[$type] = $toField->invoke($setup, $question, 'en_US')['type'];
        }

        $this->assertSame(
            [
                'email' => 'email',
                'url' => 'url',
                'number' => 'number',
                'duration' => 'duration',
                'secret' => 'secret',
                'string' => 'text',
            ],
            $types
        );
    }
}
