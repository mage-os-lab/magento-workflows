<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebhook\Test\Integration;

use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\WebsiteRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Connection\ConnectionManager;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Connection\ConnectionUsage;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;
use MageOS\Workflows\Model\Trigger\TriggerAvailability;
use MageOS\Workflows\Model\Trigger\TriggerSettings;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use MageOS\WorkflowsWebhook\Model\Receiver;
use MageOS\WorkflowsWebhook\Model\WebhookConnection;
use MageOS\WorkflowsWebhook\Model\WebhookStart;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class WebhookTest extends TestCase
{
    use RunsWorkflows;

    private string $key;
    private string $store;

    protected function setUp(): void
    {
        $this->holdQueue();
        $this->key = random_bytes(32);
        $this->store = (string) $this->om()->get(StoreManagerInterface::class)->getDefaultStoreView()->getCode();
        $this->om()->get(ConnectionManager::class)
            ->connect('ParcelDesk', WebhookConnection::TYPE, 'whsec_' . base64_encode($this->key));
    }

    public function testTheEditorShowsTheConnectionWithoutItsKeyAndRecordsUsage(): void
    {
        self::assertTrue($this->om()->get(TriggerAvailability::class)->isAvailable(WebhookStart::EVENT));
        $form = $this->om()->get(TriggerSettings::class)->getForm(WebhookStart::EVENT);
        self::assertNotNull($form);
        self::assertContains('ParcelDesk', array_column($form['fields'][0]['options'], 'value'));
        self::assertStringNotContainsString(base64_encode($this->key), (string) json_encode($form));

        $workflow = $this->incoming();
        $usage = $this->om()->get(ConnectionUsage::class)->getAll();
        self::assertContains($workflow, array_column($usage['parceldesk'], 'workflow_id'));
        self::assertSame(0, (int) $this->db()->fetchOne(
            $this->db()->select()->from($this->table('async_event_subscriber'), ['COUNT(*)'])
                ->where('recipient_url = ?', 'workflow:' . $workflow)
        ));
    }

    public function testARepeatedDeliveryStartsOneRunAndUsesOnlyTheDeclaredFields(): void
    {
        $id = $this->incoming();
        $other = $this->incoming();
        $body = $this->body($id);
        self::assertSame(202, $this->send($body));
        self::assertSame(202, $this->send($body));
        $this->work();

        $run = $this->onlyRun($id);
        self::assertSame('complete', $run['status']);
        self::assertSame('Parcel 7021 is ready', $run['output']['message']);
        self::assertSame('msg_one', $run['trigger']['delivery_id']);
        self::assertSame('delivery.ready', $run['trigger']['event_type']);
        self::assertArrayNotHasKey('other', $run['trigger']);
        self::assertSame(0, $run['entity']);
        self::assertSame([], $this->runs($other));

        self::assertSame(202, $this->send($body, 'msg_two'));
        $this->work();
        self::assertCount(2, $this->runs($id));
    }

    public function testChangingTheKeyImmediatelyRetiresTheOldOne(): void
    {
        $id = $this->incoming();
        $body = $this->body($id);
        $replacement = random_bytes(32);
        $this->om()->get(ConnectionManager::class)->replace('ParcelDesk', 'whsec_' . base64_encode($replacement));
        self::assertSame(401, $this->send($body));
        $this->key = $replacement;
        self::assertSame(202, $this->send($body));
        $this->work();
        self::assertSame('complete', $this->onlyRun($id)['status']);
    }

    /**
     * @magentoDataFixture Magento/Store/_files/website.php
     */
    public function testOnlyTheSelectedConnectionCanStartAnEligibleWorkflow(): void
    {
        $website = $this->om()->get(WebsiteRepositoryInterface::class)->get('test');
        $this->om()->get(ConnectionManager::class)
            ->connect('AnotherSender', WebhookConnection::TYPE, 'whsec_' . base64_encode(random_bytes(32)));
        $ids = [
            $this->incoming('AnotherSender'),
            $this->incoming('ParcelDesk', WorkflowInterface::STATUS_DISABLED),
            $this->incoming('ParcelDesk', WorkflowInterface::STATUS_ENABLED, [(int) $website->getId()]),
            $this->workflow('sales.order.created', 'sales_order', [['flow.log', ['message' => 'order']]]),
        ];
        foreach ($ids as $id) {
            self::assertSame(202, $this->send($this->body($id)));
        }
        $id = $this->incoming();
        self::assertSame(202, $this->send($this->body($id, 'admin')));
        self::assertSame(202, $this->send($this->body($id, 'missing_store')));
        WorkflowSuppression::scope(fn () => $this->send($this->body($id)));
        $this->work();
        foreach (array_merge([$id], $ids) as $target) {
            self::assertSame([], $this->runs($target));
        }
    }

    public function testInvalidMessagesAndDeletedKeysAreRefused(): void
    {
        $id = $this->incoming();
        $body = $this->body($id);
        self::assertSame(400, $this->send('{}'));
        self::assertSame(401, $this->send($body, 'msg_one', -3600));
        self::assertSame(401, $this->send($body, 'msg_one', 0, ' '));
        $this->om()->get(ConnectionStore::class)->delete('ParcelDesk');
        self::assertSame(401, $this->send($body));
        self::assertSame([], $this->runs($id));
    }

    public function testAnOrdinaryPasswordIsNotASigningConnection(): void
    {
        $this->om()->get(ConnectionManager::class)->connect('OldKey', '', base64_encode(random_bytes(32)));
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Choose a connection for Incoming Webhook');
        $this->incoming('OldKey');
    }

    /**
     * @param int[] $websites
     */
    private function incoming(
        string $connection = 'ParcelDesk',
        int $status = WorkflowInterface::STATUS_ENABLED,
        array $websites = []
    ): int {
        $workflow = $this->createWorkflow([
            'status' => $status,
            'websiteIds' => $websites,
            'entityType' => 'none',
            'triggerRef' => WebhookStart::EVENT,
            'definition' => [
                'schema' => 5,
                'trigger_config' => ['connection' => $connection],
                'entry' => 'note',
                'steps' => ['note' => [
                    'type' => 'action',
                    'action' => 'flow.log',
                    'config' => ['message' => '{{ trigger.reference }} is {{ trigger.status }}'],
                    'next' => null,
                ]],
            ],
        ]);
        return (int) $workflow->getWorkflowId();
    }

    private function body(int $id, ?string $store = null): string
    {
        return json_encode([
            'type' => 'delivery.ready',
            'data' => [
                'workflow_id' => $id,
                'store' => $store ?? $this->store,
                'connection' => 'ParcelDesk',
                'reference' => 'Parcel 7021',
                'status' => 'ready',
                'entity_id' => 45,
                'other' => 'ignored',
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function send(string $body, string $id = 'msg_one', int $offset = 0, string $extra = ''): int
    {
        $timestamp = (string) (time() + $offset);
        $digest = hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $this->key, true);
        return $this->om()->get(Receiver::class)
            ->receive($body . $extra, $id, $timestamp, 'v1,' . base64_encode($digest));
    }
}
