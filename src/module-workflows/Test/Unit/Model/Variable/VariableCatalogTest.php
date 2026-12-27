<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Variable;

use Magento\Framework\DataObject;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\PreviewsEmailInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\FindRecords;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Lookup\RecordUrls;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Model\Variable\ReadableValue;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\Workflows\Test\Unit\Stub\StubHydrationProvider;
use MageOS\Workflows\Test\Unit\Stub\StubRecordAccess;
use MageOS\Workflows\Test\Unit\Stub\StubRecordSearch;
use MageOS\Workflows\Test\Unit\Stub\StubRecordSource;
use MageOS\Workflows\Test\Unit\Stub\StubRecordsAction;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubStores;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\Workflows\Test\Unit\Stub\StubVariableResolver;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

class VariableCatalogTest extends TestCase
{
    private const EVENT = 'sales.invoice.created';

    private VariableCatalog $catalog;

    public function setUp(): void
    {
        $registry = new StubTriggerRegistry(
            [self::EVENT => [
                'label' => 'Invoice Created',
                'document' => 'invoice',
                'id_field' => 'order_id',
                'fields' => [['name' => 'invoice.increment_id', 'label' => 'Invoice number', 'sample' => '45']],
            ]],
            ['sales_order' => ['type' => 'sales_order', 'label' => 'Order', 'fields' => [
                ['name' => 'grand_total', 'label' => 'Order total', 'sample' => '129.00'],
                [
                    'name' => 'items',
                    'label' => 'Ordered products',
                    'sample' => '[{"sku": "24-MB01", "name": "Duffle Bag", "qty_ordered": "2"}]',
                ],
                ['name' => 'entity_id', 'label' => 'Order ID', 'sample' => '123', 'common' => false],
            ]]]
        );
        $this->catalog = $this->createCatalog($registry, new TriggerPayload($registry, new StubHydrationProvider([
            'sales_order:9' => new DataObject([
                'entity_id' => 9,
                'grand_total' => '39.0000',
                'weight' => '1.5',
                'items' => [['name' => 'Bag', 'sku' => 'A', 'qty_ordered' => '2.0000', 'options' => []]],
                'addresses' => [37 => ['email' => 'jane@example.com']],
                'payment' => ['method' => 'checkmo', 'cc_number_enc' => 'secret'],
                'not a path' => 'x',
            ]),
        ]), new StubRecordAccess()), new ActionPool(['data.find_orders' => new StubRecordsAction()]));
    }

    private function createCatalog(
        StubTriggerRegistry $registry,
        TriggerPayload $payload,
        ActionPool $actionPool
    ): VariableCatalog {
        return new VariableCatalog(
            $registry,
            $payload,
            $actionPool,
            new LoopItems(new StubScopeConfig()),
            new ReadableValue($actionPool),
            new ShopFormats(new StubTimezone(), new StubScopeConfig(), new StubStores()),
            new RecordUrls(new StubBackendUrl())
        );
    }

    public function testThePickerDoesNotEvenQueryExamplesThatExpireDuringAWait(): void
    {
        $registry = new StubTriggerRegistry();
        $payload = new TriggerPayload($registry, new StubHydrationProvider([]), new StubRecordAccess());
        $search = new StubRecordSearch();
        $action = new FindRecords($search, new StubRecordSource(), 'data.find_orders');
        $catalog = $this->createCatalog($registry, $payload, new ActionPool([$action->getCode() => $action]));
        $definition = Definition::fromArray(['schema' => 5, 'entry' => 'find', 'steps' => [
            'find' => ['type' => 'action', 'action' => $action->getCode(), 'next' => 'hold'],
            'hold' => ['type' => 'delay', 'config' => ['duration' => 'P1D', 'follow_changes' => true], 'next' => 'end'],
            'end' => ['type' => 'stop'],
        ]]);
        self::assertSame([], $catalog->getStepVariables($definition, 'end', [], [], withRecords: true));
        self::assertSame([], $search->lastSearch);
        self::assertTrue([] !== $catalog->getStepVariables($definition, 'hold', [], [], withRecords: true));
        self::assertTrue([] !== $search->lastSearch);
    }

    public function testCountOnlyOffersNoListOrFirstRecord(): void
    {
        $registry = new StubTriggerRegistry();
        $payload = new TriggerPayload($registry, new StubHydrationProvider([]), new StubRecordAccess());
        $search = new StubRecordSearch();
        $action = new FindRecords($search, new StubRecordSource(), 'data.find_orders');
        $catalog = $this->createCatalog($registry, $payload, new ActionPool([$action->getCode() => $action]));
        $definition = Definition::fromArray(['schema' => 5, 'entry' => 'find', 'steps' => [
            'find' => ['type' => 'action', 'action' => $action->getCode(), 'config' => ['result' => 'count'], 'next' => 'end'],
            'end' => ['type' => 'stop'],
        ]]);
        $variables = $catalog->getStepVariables($definition, 'end', [], []);
        $this->assertSame(['steps.find.count'], array_column($variables, 'path'));
        $this->assertSame([], $search->lastSearch);
    }

    public function testNamesKnownFieldsAndListsTheRestByCode(): void
    {
        $variables = [];
        foreach ($this->catalog->getVariables('event', self::EVENT, 'sales_order', 9) as $variable) {
            $variables[$variable['path']] = $variable;
        }

        $this->assertSame(
            ['Invoice number', 'Invoice Created', true, '45'],
            $this->pick($variables['trigger.invoice.increment_id'])
        );
        $this->assertSame(['Order total', 'Order', true, '$39.00'], $this->pick($variables['trigger.grand_total']));
        $this->assertSame(
            ['money', '39.0000'],
            [$variables['trigger.grand_total']['kind'], $variables['trigger.grand_total']['raw']]
        );
        $this->assertSame(['Weight', 'Order', false, '1.5'], $this->pick($variables['trigger.weight']));
        $this->assertSame(
            [true, false],
            [$variables['trigger.grand_total']['named'], $variables['trigger.weight']['named']]
        );
        // The common ones are for beginners, all others keep their name
        $this->assertSame(['Order ID', 'Order', false, '9'], $this->pick($variables['trigger.entity_id']));
        $this->assertSame('Payment: Method', $variables['trigger.payment.method']['label']);
        // An address by its ID exists in no other order
        $this->assertSame([], preg_grep('/addresses\./', array_keys($variables)));
        $this->assertFalse(isset($variables['trigger.payment.cc_number_enc']));
        $this->assertFalse(isset($variables['trigger.not a path']));
    }

    public function testAListSaysHowItIsUsuallyShown(): void
    {
        $variables = array_column($this->catalog->getVariables('event', self::EVENT, 'sales_order', 9), null, 'path');
        $items = $variables['trigger.items'];

        $this->assertSame('list', $items['type']);
        $this->assertSame(['name', 'sku', 'qty_ordered'], $items['columns']);
        $this->assertSame(['name' => 'Name', 'sku' => 'SKU', 'qty_ordered' => 'Quantity'], $items['column_labels']);
        $this->assertSame('[qty_ordered] × [name] ([sku])', $items['usual_line']);
        $this->assertSame('name: Name, sku: SKU, qty_ordered: Quantity', $items['usual_columns']);
        $this->assertSame('2 × Bag (A)', $items['sample']);

        // In a new shop, and for somebody who may not see orders
        $items = array_column($this->catalog->getVariables('event', self::EVENT, 'sales_order'), null, 'path')['trigger.items'];
        $this->assertSame(['list', '2 × Duffle Bag (24-MB01)'], [$items['type'], $items['sample']]);
        $this->assertSame('name: Name, sku: SKU, qty_ordered: Quantity', $items['usual_columns']);
    }

    public function testTotalsAreATableAndNoListToGoThrough(): void
    {
        $registry = new StubTriggerRegistry([], ['sales_order' => ['type' => 'sales_order', 'label' => 'Order', 'fields' => [
            ['name' => 'totals', 'label' => 'Order totals', 'sample' => '{"subtotal": "68.00", "total": "71.81"}'],
        ]]]);
        $payload = new TriggerPayload($registry, new StubHydrationProvider([]), new StubRecordAccess());
        $variables = $this->createCatalog($registry, $payload, new ActionPool())->getVariables('event', '', 'sales_order');
        $totals = array_column($variables, null, 'path')['trigger.totals'];

        $this->assertSame(
            ['list', 'record', true, 'subtotal: Subtotal, total: Total', 'Subtotal: $68.00, Total: $71.81', []],
            [$totals['type'], $totals['kind'], $totals['often'], $totals['usual_columns'], $totals['sample'],
                $totals['record_types']]
        );
    }

    public function testTheLinkToLeaveTheNewsletterIsNoButton(): void
    {
        $registry = new StubTriggerRegistry([], ['customer' => ['type' => 'customer', 'label' => 'Customer', 'fields' => [
            ['name' => 'unsubscribe_url', 'label' => 'Unsubscribe link', 'sample' => 'https://shop.test/unsubscribe'],
        ]]]);
        $payload = new TriggerPayload($registry, new StubHydrationProvider([]), new StubRecordAccess());
        $variables = $this->createCatalog($registry, $payload, new ActionPool())->getVariables('event', '', 'customer');

        $this->assertSame(
            'link: "Unsubscribe"',
            array_column($variables, null, 'path')['trigger.unsubscribe_url']['format']
        );
    }

    public function testALinkSaysWhatItsButtonIsCalled(): void
    {
        $order = array_column($this->catalog->getVariables('event', self::EVENT, 'sales_order', 9), null, 'path');
        $link = $order['workflow.record_url'];
        $this->assertSame(
            ['Link to the order (for your team)', 'link', 'https://shop.test/admin/sales/order/view/order_id/9'],
            [$link['label'], $link['kind'], $link['sample']]
        );
        $this->assertSame('button: "Open in the admin"', $link['format']);
        $this->assertSame('button: "Open the run"', $order['workflow.run_url']['format']);
        $this->assertFalse(isset($order['trigger.grand_total']['format']));

        $registry = new StubTriggerRegistry([], ['customer' => ['type' => 'customer', 'label' => 'Customer', 'fields' => [
            ['name' => 'unsubscribe_url', 'label' => 'Link to unsubscribe', 'sample' => 'https://shop.test/bye'],
        ]]]);
        $payload = new TriggerPayload($registry, new StubHydrationProvider([]), new StubRecordAccess());
        $customer = $this->createCatalog($registry, $payload, new ActionPool())->getVariables('event', '', 'customer');
        $this->assertSame(
            'link: "Unsubscribe"',
            array_column($customer, null, 'path')['trigger.unsubscribe_url']['format']
        );

        // Carts have no page in the admin
        $cart = array_column($this->catalog->getVariables('event', '', 'quote'), null, 'path');
        $this->assertFalse(isset($cart['workflow.record_url']));
    }

    public function testResultsOfEmailsComeLast(): void
    {
        $email = new class extends StubAction implements DescribesOutputInterface, PreviewsEmailInterface {
            public function getOutputFields(): array
            {
                return ['subject' => 'Subject'];
            }

            public function previewEmail(ExecutionContextInterface $ctx, array $config): array
            {
                return [];
            }
        };
        $payload = new TriggerPayload(new StubTriggerRegistry(), new StubHydrationProvider([]), new StubRecordAccess());
        $pool = new ActionPool(['notify.email' => $email, 'data.find_orders' => new StubRecordsAction()]);
        $definition = Definition::fromArray(['schema' => 5, 'entry' => 'mail', 'steps' => [
            'mail' => ['type' => 'action', 'action' => 'notify.email', 'next' => 'find'],
            'find' => ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'end'],
            'end' => ['type' => 'stop'],
        ]]);
        $variables = $this->createCatalog(new StubTriggerRegistry(), $payload, $pool)
            ->getStepVariables($definition, 'end', [], []);

        $this->assertSame('steps.find.items', $variables[0]['path']);
        $this->assertTrue($variables[0]['often']);
        $last = end($variables);
        $this->assertSame(['steps.mail.subject', false], [$last['path'], $last['common']]);
    }

    public function testEveryOfferedTextResolvesToItsSample(): void
    {
        $resolver = new StubVariableResolver();
        $ctx = new ExecutionContext(
            new WorkflowExecutionStub('uuid', 9, 1),
            $this->catalog->getSamplePayload('event', self::EVENT, 'sales_order', 9),
            [],
            ['id' => 1, 'name' => 'Test', 'entity_type' => 'sales_order']
        );
        foreach ($this->catalog->getVariables('event', self::EVENT, 'sales_order', 9) as $variable) {
            if (str_starts_with($variable['path'], 'trigger.') && $variable['type'] === 'text') {
                $this->assertSame(
                    (string) $variable['sample'],
                    $resolver->resolveMessage('{{ ' . $variable['path'] . ' }}', $ctx),
                    $variable['path']
                );
                $this->assertSame(
                    (string) $variable['raw'],
                    $resolver->resolve('{{ ' . $variable['path'] . ' }}', $ctx),
                    $variable['path']
                );
            }
        }
    }

    public function testAnInnerStepSeesBothItemsAndTheStepsOnItsParentOnlyWhileInside(): void
    {
        $definition = Definition::fromArray(['schema' => 5, 'entry' => 'orders', 'steps' => [
            'lines' => ['type' => 'foreach', 'list' => 'item.lines', 'body' => 'inside', 'next' => 'receipt'],
            'orders' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'lines', 'next' => null],
            'inside' => ['type' => 'action', 'action' => 'flow.log', 'next' => null],
            'receipt' => ['type' => 'stop'],
        ]]);
        $trigger = [['path' => 'trigger.items', 'columns' => ['number']]];
        $payload = ['items' => [['number' => '100', 'lines' => [['sku' => 'hat']]]]];
        $at = fn (string $step): array => array_column(
            $this->catalog->getStepVariables($definition, $step, $trigger, $payload),
            null,
            'path'
        );
        self::assertSame(['sku'], $at('lines')['item.lines']['columns']);
        self::assertSame('100', $at('inside')['loop.parent.number']['raw']);
        self::assertSame('hat', $at('inside')['item.sku']['raw']);
        self::assertNull($definition->getLoopOf('orders'));
        self::assertSame('orders', $definition->getLoopOf('lines'));
        self::assertSame('lines', $definition->getLoopOf('inside'));
        self::assertFalse(isset($at('receipt')['loop.parent.number']));
        self::assertArrayHasKey('steps.lines.count', $at('receipt'));
    }

    public function testAStepSeesEarlierResultsAndTheCurrentItem(): void
    {
        $definition = Definition::fromArray(['schema' => 5, 'entry' => 'find', 'steps' => [
            'find' => ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'loop'],
            'loop' => ['type' => 'foreach', 'list' => 'steps.find.items', 'body' => 'in', 'next' => 'after'],
            'in' => ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'in2'],
            'in2' => ['type' => 'stop'],
            'after' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'end', 'next' => null],
            'end' => ['type' => 'stop'],
        ]]);
        $trigger = $this->catalog->getVariables('event', self::EVENT, 'sales_order', 9);
        $payload = $this->catalog->getSamplePayload('event', self::EVENT, 'sales_order', 9);
        $offered = fn (string $step): array => array_column(
            $this->catalog->getStepVariables($definition, $step, $trigger, $payload),
            null,
            'path'
        );

        $this->assertSame([], $offered('find'));
        $this->assertSame(['sales_order', 'customer'], $offered('loop')['steps.find.items']['record_types']);
        $this->assertSame('Order number', $offered('in')['item.increment_id']['label']);
        $this->assertSame(
            ['steps.find.items', 'steps.find.count', 'steps.find.first.increment_id', 'steps.find.first.customer_id',
                'steps.in.items', 'steps.in.count', 'steps.in.first.increment_id', 'steps.in.first.customer_id',
                'item.increment_id', 'item.customer_id', 'loop.index'],
            array_keys($offered('in2'))
        );
        $this->assertSame('First found: Order number', $offered('in')['steps.find.first.increment_id']['label']);
        $this->assertSame(
            ['steps.find.items', 'steps.find.count', 'steps.find.first.increment_id', 'steps.find.first.customer_id',
                'steps.loop.count', 'steps.loop.succeeded', 'steps.loop.failed'],
            array_keys($offered('after'))
        );
        $this->assertSame(['SKU', 'Current item', true, 'A'], $this->pick($offered('end')['item.sku']));
    }

    public function testValuesSayWhichStepTheyComeFrom(): void
    {
        $ask = ['type' => 'approval', 'config' => ['title' => 'OK?', 'timeout' => 'P1D']];
        $edges = ['on_rejected' => null, 'on_timeout' => null];
        $find = ['type' => 'action', 'action' => 'data.find_orders'];
        $definition = Definition::fromArray(['schema' => 5, 'entry' => 'ask', 'steps' => [
            'ask' => $ask + $edges + ['on_approved' => 'tom'],
            'tom' => $ask + $edges + ['on_approved' => 'find'],
            'find' => $find + ['next' => 'more'],
            'more' => $find + ['next' => 'end'],
            'end' => ['type' => 'stop'],
        ], 'ui' => ['nodes' => ['tom' => ['title' => 'Ask Tom']]]]);
        $offered = array_column($this->catalog->getStepVariables($definition, 'end', [], []), null, 'path');
        $labels = array_column($offered, 'label', 'path');

        $this->assertSame('Note about the decision (Ask for approval)', $labels['steps.ask.note']);
        $this->assertSame('Note about the decision (Ask Tom)', $labels['steps.tom.note']);
        $this->assertSame('Ask Tom', $offered['steps.tom.note']['group']);
        $this->assertSame('Note about the decision', $offered['steps.tom.note']['name']);
        $this->assertSame('Number of orders (data.find_orders)', $labels['steps.find.count']);
        $this->assertSame('Number of orders (data.find_orders 2)', $labels['steps.more.count']);

        $offered = array_column($this->catalog->getStepVariables($definition, 'tom', [], []), 'label', 'path');
        $this->assertSame('Note about the decision', $offered['steps.ask.note'], 'Nothing to mix it up with');
    }

    public function testTheCustomerOfAnEventIsKnownByNameAndEmail(): void
    {
        $registry = new StubTriggerRegistry(['review' => ['label' => 'Review', 'fields' => [
            ['name' => 'customer_email', 'label' => 'Customer email', 'sample' => 'jane@example.com'],
        ]]], []);
        $jane = new DataObject(['email' => 'a@b.test', 'firstname' => 'Ann', 'lastname' => 'Lee']);
        $payload = new TriggerPayload($registry, new StubHydrationProvider([
            'customer:5' => $jane,
            'catalog_product:1' => new DataObject(['sku' => 'A']),
        ]), new StubRecordAccess());
        $catalog = $this->createCatalog($registry, $payload, new ActionPool());
        $ann = ['customer_email' => 'a@b.test', 'customer_firstname' => 'Ann', 'customer_lastname' => 'Lee'];

        $this->assertSame(
            ['customer_id' => 5, 'sku' => 'A'] + $ann,
            $payload->complete('catalog_product', 1, ['customer_id' => 5])
        );
        $this->assertSame(['customer_id' => 0, 'sku' => 'A'], $payload->complete('catalog_product', 1, ['customer_id' => 0]));
        $this->assertSame('jane@example.com', $catalog->getSamplePayload('event', 'review', 'x', 1)['customer_email']);
        // A test with another customer writes to that one
        $this->assertSame(
            'a@b.test',
            $catalog->getSamplePayload('event', 'review', 'x', 1, ['customer_id' => 5])['customer_email']
        );
    }

    public function testStepsAfterAnApprovalKnowWhoDecidedAndWhy(): void
    {
        $definition = Definition::fromArray(['schema' => 4, 'entry' => 'ask', 'steps' => [
            'ask' => [
                'type' => 'approval',
                'config' => [
                    'title' => 'Refund?',
                    'timeout' => 'P1D',
                    'payload_fields' => [
                        ['key' => 'amount', 'label' => 'Amount', 'type' => 'number'],
                        ['key' => 'call', 'label' => 'Call first?', 'type' => 'boolean'],
                    ],
                ],
                'on_approved' => 'end',
                'on_rejected' => null,
                'on_timeout' => null,
            ],
            'end' => ['type' => 'stop'],
        ]]);

        $variables = $this->catalog->getStepVariables($definition, 'end', [], []);
        $this->assertSame([
            'steps.ask.decided_by' => 'Decided by',
            'steps.ask.note' => 'Note about the decision',
            'steps.ask.payload.amount' => 'Amount',
            'steps.ask.payload.call' => 'Call first?',
        ], array_column($variables, 'label', 'path'));
        $this->assertSame(['text', 'text', 'number', 'yesno'], array_column($variables, 'kind'));
    }

    public function testUsesExampleValuesWithoutAnEntity(): void
    {
        $this->assertSame([
            'invoice' => ['increment_id' => '45'],
            'grand_total' => '129.00',
            'items' => [['sku' => '24-MB01', 'name' => 'Duffle Bag', 'qty_ordered' => '2']],
            'entity_id' => '123',
        ], $this->catalog->getSamplePayload('event', self::EVENT, 'sales_order', 0));
    }

    public function testAScheduledRunKnowsItsTimesEvenWithoutARecord(): void
    {
        $paths = array_column($this->catalog->getVariables('schedule', '0 9 * * *', 'none'), 'path');

        $this->assertSame(
            ['trigger.scheduled_at', 'trigger.last_run_at'],
            array_values(preg_grep('/^trigger\./', $paths))
        );
    }

    /**
     * @param array<string, mixed> $variable
     * @return array<int, mixed>
     */
    private function pick(array $variable): array
    {
        return [$variable['label'], $variable['group'], $variable['common'], $variable['sample']];
    }
}
