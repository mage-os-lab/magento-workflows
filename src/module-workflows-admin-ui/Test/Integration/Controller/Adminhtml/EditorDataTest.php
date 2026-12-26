<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Model\Search\ConditionSql;
use MageOS\WorkflowsCustomer\Model\Rule\Condition\Customer\Attribute as CustomerAttribute;
use MageOS\WorkflowsCustomer\Model\Rule\Condition\Customer\Combine as CustomerCombine;
use MageOS\WorkflowsSales\Model\Rule\Condition\Order\Attribute;
use MageOS\WorkflowsSales\Model\Rule\Condition\Order\Combine;

/**
 * What the editor asks for while somebody builds a workflow
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class EditorDataTest extends AbstractBackendController
{
    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/data/options';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::view';

    public function testChoicesOfASetting(): void
    {
        $answer = $this->ask('options', ['source' => 'order_statuses', 'q' => 'pend']);

        $this->assertContains(['value' => 'pending', 'label' => 'Pending'], $answer['options']);
    }

    public function testConditionsForARecord(): void
    {
        $answer = $this->ask('conditionMeta', ['entity_type' => 'sales_order']);

        $this->assertSame([true, Combine::class], [$answer['success'], $answer['root']]);
    }

    public function testFieldsOfACondition(): void
    {
        $answer = $this->ask('conditionMeta', ['entity_type' => 'sales_order', 'node_type' => Attribute::class]);

        $this->assertArrayHasKey('grand_total', $answer['node']['attributes']);
    }

    public function testConditionsOfASearch(): void
    {
        $answer = $this->ask('conditionMeta', ['entity_type' => 'data.find_orders']);

        $this->assertSame([true, ConditionSql::TYPE_GROUP], [$answer['success'], $answer['root']]);
    }

    public function testNumberOfMatches(): void
    {
        $answer = $this->ask('matchCount', ['entity' => 'data.find_orders']);
        $this->assertSame(['count' => 0, 'more' => false, 'message' => null, 'warning' => null], $answer);
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/three_customers.php
     */
    public function testSaysWhenTheMaximumLeavesSomeOut(): void
    {
        $answer = $this->ask('matchCount', ['entity' => 'data.find_customers', 'limit' => '2']);
        $this->assertSame([3, '3 match, only 2 are used.'], [$answer['count'], $answer['warning']]);
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/three_customers.php
     */
    public function testTheMaximumIsNoTopicWhenAllFit(): void
    {
        $this->assertNull($this->ask('matchCount', ['entity' => 'data.find_customers', 'limit' => '3'])['warning']);
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/three_customers.php
     */
    public function testATestStartsWithTheNewestRecordTheWorkflowRunsFor(): void
    {
        $this->getRequest()->setMethod('POST');
        $labels = function (string $email): array {
            $this->getRequest()->setPostValue([
                'entity_type' => 'customer',
                'trigger_type' => 'manual',
                'conditions_serialized' => json_encode(['type' => CustomerCombine::class, 'conditions' => [
                    ['type' => CustomerAttribute::class, 'attribute' => 'email', 'operator' => '==', 'value' => $email],
                ]]),
                'definition' => '{"schema":5,"entry":null,"steps":{}}',
            ]);
            return array_column($this->ask('entitySearch', [])['items'], 'label');
        };
        $newest = $labels('nobody@example.com');
        $this->assertCount(3, $newest);

        $oldest = $labels('customer@search.example.com');

        $this->assertSame([$newest[2], $newest[0], $newest[1]], $oldest);
        $this->assertStringContainsString('customer@search.example.com', $oldest[0]);
    }

    public function testValuesOfAStep(): void
    {
        $answer = $this->ask('variables', [
            'entity_type' => 'sales_order',
            'trigger_type' => 'event',
            'trigger_ref' => 'sales.order.created',
        ]);

        $this->assertContains('trigger.increment_id', array_column($answer['variables'], 'path'));
        $this->assertNull($answer['entity_id']);
        $this->assertSame([], $answer['recent']);
    }

    /**
     * @dataProvider mistakes
     * @param array<string, string> $params
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mistakes')]
    public function testMistakesAreExplained(string $action, array $params, int $status): void
    {
        $answer = $this->ask($action, $params);

        $this->assertSame($status, $this->getResponse()->getHttpResponseCode());
        $this->assertSame(['error'], array_keys($answer));
        $this->assertNotSame('', $answer['error']);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>, 2: int}>
     */
    public static function mistakes(): array
    {
        return [
            'no source' => ['options', [], 400],
            'unknown source' => ['options', ['source' => 'nothing'], 404],
            'no kind of record' => ['conditionMeta', [], 400],
            'unknown kind of record' => ['conditionMeta', ['entity_type' => 'nothing'], 400],
            'class that is no condition' => [
                'conditionMeta',
                ['entity_type' => 'sales_order', 'node_type' => \Magento\Sales\Model\Order::class],
                400,
            ],
            'unknown search' => ['matchCount', ['entity' => 'nothing'], 400],
            'broken conditions' => ['matchCount', ['entity' => 'data.find_orders', 'conditions' => '{"a"'], 400],
            'values of nothing' => ['variables', [], 400],
            'broken steps' => [
                'variables',
                ['entity_type' => 'sales_order', 'definition' => '{', 'step_key' => 's1'],
                400,
            ],
        ];
    }

    /**
     * @param array<string, string> $params
     * @return array<string, mixed>
     */
    private function ask(string $action, array $params): array
    {
        $this->getRequest()->setParams($params);
        $this->dispatch('backend/mageos_workflows/data/' . $action);

        return json_decode((string) $this->getResponse()->getBody(), true);
    }
}
