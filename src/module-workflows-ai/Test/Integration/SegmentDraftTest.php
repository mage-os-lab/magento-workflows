<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Test\Integration;

use Magento\Framework\Acl\Builder;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Module\Manager;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Model\Validation\Check\CompletenessCheck;
use MageOS\WorkflowsAi\Model\Draft\DraftWriter;
use MageOS\WorkflowsAi\Model\Draft\Instructions;
use MageOS\WorkflowsAi\Model\Provider;
use MageOS\WorkflowsAi\Test\Unit\Stub\ProviderStub;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentCatalog;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class SegmentDraftTest extends AbstractBackendController
{
    /** @var string */
    protected $uri = 'backend/mageos_workflows_ai/workflow/draft';

    /** @var string */
    protected $resource = 'MageOS_Workflows::manage';

    /** @var string */
    protected $httpMethod = 'POST';

    private function requirePacks(): void
    {
        $modules = $this->_objectManager->get(Manager::class);
        foreach (['MageOS_WorkflowsCustomer', 'MageOS_WorkflowsActionsCore'] as $module) {
            if (!$modules->isEnabled($module)) {
                self::markTestSkipped($module . ' is not installed.');
            }
        }
    }

    public function testTheMerchantReviewsCriteriaWithoutCreatingASelectionOrSendingLocalValues(): void
    {
        $this->requirePacks();
        $segments = $this->_objectManager->get(SegmentCatalog::class);
        $saved = $segments->prepare(1, 'all', [
            ['field' => 'orders', 'operator' => 'gte', 'value' => '3'],
        ], 'Private store segment');
        $segments->save($saved);
        $before = $segments->options();
        $provider = new ProviderStub([$this->reply(), $this->reply()]);
        $this->_objectManager->addSharedInstance($provider, Provider::class);
        $this->getRequest()->setMethod('POST')->setPostValue([
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'prompt' => 'Log when a buyer reaches two orders.',
        ]);
        $this->dispatch($this->uri);
        $answer = json_decode((string) $this->getResponse()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($answer['ok'], $answer['error'] ?? '');
        self::assertCount(1, $provider->requests);
        self::assertStringContainsString('trigger_suggestion', $provider->requests[0]['instructions']);
        self::assertSame(['segment' => ['match' => 'all', 'rules' => [
            ['field' => 'orders', 'operator' => 'gte', 'value' => '2'],
        ]]], $answer['trigger_suggestion']);
        $current = $answer['workflow'];
        self::assertSame('customer.segment_joined', $current['trigger_ref']);
        self::assertStringContainsString('each time a customer joins', $answer['summary']);
        self::assertStringContainsString('leave and return', $answer['summary']);
        $definition = json_decode($current['definition'], true);
        self::assertArrayNotHasKey('trigger_config', $definition);
        self::assertSame(['Choose the segment.'], $answer['setup_notes']);
        self::assertSame([], $answer['open_points']);
        self::assertStringNotContainsString('rules', $current['definition']);
        self::assertContains(CompletenessCheck::CODE_STEP_INCOMPLETE, array_column($answer['messages'], 'code'));

        // After the admin chooses a different saved segment, a second request cannot replace it.
        $definition['trigger_config'] = ['segment' => $saved->code];
        $current['definition'] = json_encode($definition, JSON_THROW_ON_ERROR);
        $answer = $this->_objectManager->get(DraftWriter::class)->write('Make the log shorter.', $current);
        self::assertArrayNotHasKey('trigger_suggestion', $answer);
        self::assertSame($saved->code, json_decode($answer['workflow']['definition'], true)['trigger_config']['segment']);
        $requests = json_encode($provider->requests, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($saved->code, $requests);
        self::assertStringNotContainsString($saved->name, $requests);
        self::assertSame($before, $segments->options());
    }

    public function testCannotSetASegmentByIdentifierEvenWithAValidSuggestion(): void
    {
        $this->requirePacks();
        $reply = json_decode($this->reply(), true);
        $reply['trigger']['ref'] = 'customer.segment_left';
        $first = $reply;
        $first['trigger']['config'] = ['segment' => 'not-a-merchant-choice'];
        $provider = new ProviderStub([json_encode($first, JSON_THROW_ON_ERROR), json_encode($reply, JSON_THROW_ON_ERROR)]);
        $this->_objectManager->addSharedInstance($provider, Provider::class);
        $draft = $this->_objectManager->get(DraftWriter::class)->write('Log when someone leaves a segment.', null);
        self::assertCount(2, $provider->requests);
        self::assertSame('customer.segment_left', $draft['workflow']['trigger_ref']);
        self::assertStringContainsString('each time a customer leaves', $draft['summary']);
        self::assertStringNotContainsString('only once', $draft['summary']);
        self::assertArrayNotHasKey('trigger_config', json_decode($draft['workflow']['definition'], true));
        self::assertArrayHasKey('segment', $draft['trigger_suggestion']);
    }

    public function testAWebsiteSegmentDoesNotReportGrossLifetimeSalesAsPaidAfterRefunds(): void
    {
        $this->requirePacks();
        $wrong = str_replace('Repeat buyer', 'Paid after refunds: {{ trigger.lifetime_sales }}', $this->reply());
        $provider = new ProviderStub([$wrong, $this->reply()]);
        $this->_objectManager->addSharedInstance($provider, Provider::class);
        $draft = $this->_objectManager->get(DraftWriter::class)->write('Report a change in membership.', null);
        self::assertCount(2, $provider->requests);
        self::assertStringContainsString('do not account for refunds', $provider->requests[1]['messages'][2]['text']);
        self::assertStringNotContainsString('lifetime_sales', $draft['workflow']['definition']);
    }

    public function testMembershipStepRemainsEditableUntilTheMerchantChoosesTheSegment(): void
    {
        $this->requirePacks();
        $answer = json_decode($this->reply(), true);
        $answer['trigger'] = ['type' => 'manual', 'record' => 'customer'];
        $answer['entry'] = 'member';
        $answer['steps'] = ['member' => ['type' => 'action', 'action' => 'data.customer_segment', 'next' => null]];
        $this->_objectManager->addSharedInstance(
            new ProviderStub([json_encode($answer, JSON_THROW_ON_ERROR)]),
            Provider::class
        );
        $draft = $this->_objectManager->get(DraftWriter::class)->write('Check a customer against a saved segment.', null);
        self::assertArrayNotHasKey('trigger_suggestion', $draft);
        self::assertStringContainsString('data.customer_segment', $draft['workflow']['definition']);
        self::assertNotEmpty($draft['messages']);
    }

    /** @param array<string, mixed> $rule */
    #[DataProvider('invalid')]
    public function testUnusableConditionsAreDiscardedAsAWhole(array $rule): void
    {
        $this->requirePacks();
        $reply = json_decode($this->reply(), true);
        $reply['trigger_suggestion']['segment']['rules'][] = $rule;
        $this->_objectManager->addSharedInstance(
            new ProviderStub([json_encode($reply, JSON_THROW_ON_ERROR)]),
            Provider::class
        );
        $draft = $this->_objectManager->get(DraftWriter::class)->write('Suggest an audience.', null);
        self::assertArrayNotHasKey('trigger_suggestion', $draft);
        self::assertArrayNotHasKey('trigger_config', json_decode($draft['workflow']['definition'], true));
    }

    /** @return array<string, array<int, array<string, string>>> */
    public static function invalid(): array
    {
        return [
            'group' => [['field' => 'group', 'operator' => 'eq', 'value' => '2']],
            'days' => [['field' => 'last_order', 'operator' => 'within', 'value' => '0']],
            'unknown' => [['field' => 'not_supported', 'operator' => 'eq', 'value' => '2']],
        ];
    }

    public function testSegmentInstructionsRequirePermissionToViewOrders(): void
    {
        $this->requirePacks();
        $acl = $this->_objectManager->get(Builder::class)->getAcl();
        $acl->deny($this->_auth->getUser()->getRoles(), 'Magento_Sales::actions_view');
        $system = $this->_objectManager->get(Instructions::class)->forSystem();
        self::assertStringNotContainsString('customer.segment_joined', $system);
        self::assertStringNotContainsString('customer.segment_left', $system);
        self::assertStringNotContainsString('trigger_suggestion', $system);
    }

    private function reply(): string
    {
        return <<<'JSON'
{
  "name":"Notify the team",
  "summary":"Run only once per customer.",
  "open_points":["Choose the segment."],
  "trigger":{"type":"event","ref":"customer.segment_joined","record":"customer"},
  "trigger_suggestion":{"segment":{"name":"Ignore","websiteId":40,"match":"all","rules":[
    {"field":"orders","operator":"gte","value":2,"unexpected":"ignore"}
  ]}},
  "entry":"note",
  "steps":{"note":{"type":"action","action":"flow.log","config":{"message":"Repeat buyer"},"next":null}}
}
JSON;
    }
}
