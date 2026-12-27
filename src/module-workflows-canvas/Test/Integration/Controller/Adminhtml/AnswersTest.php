<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Test\Integration\Controller\Adminhtml;

use Magento\Framework\App\Request\Http;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\WorkflowsCanvas\Block\Adminhtml\Canvas\Mount;

/**
 * The tests of the editor run without a shop. Their stand-ins answer with the names in
 * app/e2e/answers.json, so the shop must not answer with others. After a change here,
 * change that file. The tests of the editor then say what else has to follow.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 * @magentoDataFixture MageOS_WorkflowsAdminUi::Test/Integration/_files/execution_seeded.php
 */
class AnswersTest extends AbstractBackendController
{
    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/data/options';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::view';

    public function testAnInnerStepKeepsBothPositionsInTheTestPanel(): void
    {
        $order = $this->_objectManager->create(Order::class)->loadByIncrementId('100000001');
        $steps = [
            'outer' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'inner', 'next' => null],
            'inner' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'log', 'next' => null],
            'log' => ['type' => 'action', 'action' => 'flow.log',
                'config' => ['message' => '{{ loop.parent.sku }} {{ item.sku }}'], 'next' => null],
        ];
        $params = [
            'name' => 'Test an inner step',
            'entity_type' => 'sales_order',
            'trigger_type' => 'event',
            'trigger_ref' => 'sales.order.created',
            'definition' => json_encode(['schema' => 5, 'entry' => 'outer', 'steps' => $steps]),
            'entity_id' => (string) $order->getId(),
        ];
        $this->getRequest()->setParams($params)->setMethod(Http::METHOD_POST)->setPostValue($params);
        $this->dispatch('backend/mageos_workflows/data/test');
        $answer = json_decode((string) $this->getResponse()->getBody(), true);
        self::assertTrue($answer['matched'], json_encode($answer['messages'] ?? []));
        $byKey = array_column($answer['steps'], null, 'step_key');
        self::assertSame(0, $byKey['inner']['iteration']);
        self::assertSame(0, $byKey['log']['iteration']);
        self::assertSame(0, $byKey['log']['parent_iteration'] ?? null);
        self::assertSame([], $this->unknownNames($answer, $this->known('test'), 'test'));
    }

    public function testThePageOfTheEditor(): void
    {
        $this->getRequest()->setParams(['workflow_id' => $this->find('mageos_workflow_execution', 'workflow_id')]);
        $config = json_decode($this->_objectManager->create(Mount::class)->getConfigJson(), true);

        $this->assertSame([], $this->unknownNames($config, $this->known('config'), 'config'));
    }

    /**
     * @magentoConfigFixture default/reports/options/enabled 1
     * @magentoConfigFixture default/reports/options/product_view_enabled 1
     * @dataProvider answers
     * @param array<string, string> $params
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function testAnAnswer(string $kind, string $path, array $params = []): void
    {
        $steps = ['s1' => ['type' => 'action', 'action' => 'order.add_comment', 'config' => ['comment' => 'Hi'], 'next' => 's2'],
            's2' => ['type' => 'action', 'action' => 'notify.email', 'config' => [
                'to' => 'jane@example.com', 'content' => 'text', 'subject' => 'Order', 'body' => 'Hello',
            ], 'next' => null]];
        $order = $this->_objectManager->create(Order::class)->loadByIncrementId('100000001');
        $params += [
            'workflow_id' => $this->find('mageos_workflow_execution', 'workflow_id'),
            'execution_id' => $this->find('mageos_workflow_execution', 'execution_id'),
            'name' => 'Answers',
            'entity_type' => 'sales_order',
            'trigger_type' => 'event',
            'trigger_ref' => 'sales.order.created',
            'definition' => json_encode(['schema' => 5, 'entry' => 's1', 'steps' => $steps]),
            'step_key' => 's2',
            'entity_id' => (string) $order->getId(),
        ];
        $this->getRequest()->setParams($params);
        if (str_starts_with($path, 'POST ')) {
            $this->getRequest()->setMethod(Http::METHOD_POST)->setPostValue($params);
        }
        $this->dispatch('backend/' . str_replace('POST ', '', $path));
        $answer = json_decode((string) $this->getResponse()->getBody(), true);

        $this->assertIsArray($answer);
        $this->assertNull($answer['error'] ?? null);
        $this->assertSame([], $this->unknownNames($answer, $this->known($kind), $kind));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2?: array<string, string>}>
     */
    public static function answers(): array
    {
        return [
            'records' => ['entitySearch', 'mageos_workflows/data/entitySearch'],
            'values' => ['variables', 'mageos_workflows/data/variables', ['definition' => '', 'step_key' => '']],
            'values of a step' => ['variables', 'POST mageos_workflows/data/variables'],
            'a test' => ['test', 'POST mageos_workflows/data/test'],
            'preview of an email' => ['emailPreview', 'POST mageos_workflows/data/emailPreview'],
            'my email' => ['myEmail', 'POST mageos_workflows/data/myEmail'],
            'segment choices' => ['segments', 'POST mageos_workflows/data/segments', ['task' => 'choices']],
            'segment count' => [
                'segments',
                'POST mageos_workflows/data/segments',
                [
                    'task' => 'preview',
                    'criteria' => '{"websiteId":1,"match":"all","rules":[{"field":"birthday","operator":"today"}]}',
                ],
            ],
            'sales query preview' => [
                'salesPreview',
                'POST mageos_workflows/data/salesPreview',
                ['report' => '{"settings":{"report_mode":"query","query":"FROM sales SHOW orders SINCE today"},'
                    . '"grouped":"sales","websites":[]}'],
            ],
            'sales preview' => [
                'salesPreview',
                'POST mageos_workflows/data/salesPreview',
                ['report' => '{"settings":{"period":"yesterday","comparison":"previous_period"},"websites":[]}'],
            ],
            'product visits preview' => [
                'productVisitsPreview',
                'POST mageos_workflows/data/productVisitsPreview',
                ['report' => '{"grouped":"visits","websites":[],"settings":{"period":"today","group_by":"audience"}}'],
            ],
            'inventory preview' => [
                'inventoryPreview',
                'POST mageos_workflows/data/inventoryPreview',
                ['report' => '{"grouped":"inventory","websites":[],"settings":{"group_by":"sku","sort":"quantity"}}'],
            ],
            'grouped sales preview' => [
                'salesPreview',
                'POST mageos_workflows/data/salesPreview',
                ['report' => '{"grouped":"products","websites":[],"settings":{"period":"today","group_by":"sku","sort":"quantity"}}'],
            ],
            'number of matches' => [
                'matchCount',
                'POST mageos_workflows/data/matchCount',
                ['entity' => 'data.find_orders', 'limit' => '1'],
            ],
            'choices' => ['options', 'mageos_workflows/data/options', ['source' => 'approval_roles']],
            'conditions' => ['conditionMeta', 'mageos_workflows/data/conditionMeta'],
            'one condition' => [
                'conditionMeta',
                'mageos_workflows/data/conditionMeta',
                ['node_type' => \MageOS\WorkflowsSales\Model\Rule\Condition\Order\Attribute::class],
            ],
            'times' => ['schedulePreview', 'mageos_workflows/data/schedulePreview', ['trigger_ref' => '0 9 * * *']],
            'versions' => ['versions', 'mageos_workflows/workflow/versions'],
            'a version' => ['version', 'mageos_workflows/workflow/version'],
            'saving' => ['saveJson', 'POST mageos_workflows/workflow/saveJson'],
            'going live' => ['apply', 'POST mageos_workflows/workflow/apply'],
            'turning off' => ['toggle', 'POST mageos_workflows/workflow/toggle', ['enabled' => '0']],
            'a run' => ['executionSteps', 'mageos_workflows_canvas/data/executionSteps'],
        ];
    }

    /**
     * "*" stands for any name. Without an example nothing is known, and then everything is right.
     *
     * @return string[]
     */
    private function unknownNames(mixed $answer, mixed $known, string $path): array
    {
        if (!is_array($answer) || !is_array($known) || $known === []) {
            return [];
        }
        $unknown = [];
        foreach ($answer as $name => $value) {
            $key = is_int($name) && array_is_list($known) ? 0 : (array_key_exists($name, $known) ? $name : '*');
            $here = $path . '.' . (is_int($name) ? '*' : $name);
            $unknown[] = array_key_exists($key, $known) ? $this->unknownNames($value, $known[$key], $here) : [$here];
        }
        return array_values(array_unique(array_merge(...$unknown)));
    }

    private function known(string $kind): mixed
    {
        $file = dirname(__DIR__, 4) . '/app/e2e/answers.json';
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        return json_decode((string) file_get_contents($file), true)[$kind];
    }

    private function find(string $table, string $column): string
    {
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();

        return (string) $connection->fetchOne(
            $connection->select()
                ->from($resource->getTableName($table), $column)
                ->where('uuid = ?', 'aaaaaaaa-0000-0000-0000-000000000025')
        );
    }
}
