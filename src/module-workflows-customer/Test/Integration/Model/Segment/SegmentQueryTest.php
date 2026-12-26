<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCustomer\Test\Integration\Model\Segment;

use Magento\Customer\Model\Config\Share;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\DryRun\SimulationContextFactory;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Validation\WorkflowValidator;
use MageOS\WorkflowsCustomer\Action\Data\CustomerSegment;
use MageOS\WorkflowsCustomer\Model\Segment\Segment;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentCatalog;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentQuery;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 */
class SegmentQueryTest extends TestCase
{
    private AdapterInterface $db;
    private SegmentCatalog $catalog;
    private SegmentQuery $query;
    private int $id;
    private string $currency;

    protected function setUp(): void
    {
        $om = Bootstrap::getObjectManager();
        $this->db = $om->get(ResourceConnection::class)->getConnection();
        $this->catalog = $om->get(SegmentCatalog::class);
        $this->query = $om->get(SegmentQuery::class);
        $this->currency = (string) $this->catalog->website(1)->getBaseCurrencyCode();
        $this->id = $this->insert('customer_entity', [
            'email' => 'returning@segment.test', 'website_id' => 1, 'store_id' => 1, 'group_id' => 1,
            'created_at' => '2025-02-01 09:00:00', 'dob' => '1996-02-29',
        ]);
    }

    public function testChecksOneCustomerOrCountsMatchesWithTheSameWebsiteAndRefundRules(): void
    {
        $buyer = $this->catalog->prepare(1, 'all', [
            ['field' => 'orders', 'operator' => 'eq', 'value' => '2'],
            ['field' => 'spent', 'operator' => 'gte', 'value' => '74.50'],
        ]);
        $none = $this->rule('last_order', 'never');
        $this->assertTrue($this->query->contains($none, $this->id));
        $this->order(['state' => 'canceled']);
        $this->order(['store_id' => 0]);
        $this->order(['customer_is_guest' => 1]);
        $this->order(['customer_id' => null]);
        $this->assertTrue($this->query->contains($none, $this->id));
        $this->assertFalse($this->query->contains($buyer, $this->id));
        $order = $this->order(['base_total_refunded' => '25.50']);
        $this->assertFalse($this->query->contains($none, $this->id));
        $this->order(['base_currency_code' => 'ZZZ']);
        $this->assertTrue($this->query->contains($buyer, $this->id));
        $this->assertSame(['count' => 1, 'more' => false], $this->query->preview($buyer));
        $this->db->update($this->db->getTableName('sales_order'), ['base_total_refunded' => '25.51'], [
            'entity_id = ?' => $order,
        ]);
        $this->assertFalse($this->query->contains($buyer, $this->id));
        $this->assertSame(0, $this->query->preview($buyer)['count']);
    }

    public function testWebsiteLocalDayBoundariesAndLeapBirthdays(): void
    {
        $om = Bootstrap::getObjectManager();
        $zone = $om->get(RecordSearch::class)->getTimezone([1]);
        $at = new \DateTimeImmutable('2025-02-28 15:00:00', $zone);
        $start = $at->modify('-1 day')->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'));
        $this->order(['created_at' => $start->format('Y-m-d H:i:s')]);
        $within = $this->rule('last_order', 'within', 2);
        $old = $this->rule('last_order', 'before', 2);
        $birthday = $this->rule('birthday', 'today');
        $this->assertTrue($this->belongsAt($within, $at));
        $this->assertFalse($this->belongsAt($old, $at));
        $this->assertFalse($this->belongsAt($within, $at->modify('+1 day')));
        $this->assertTrue($this->belongsAt($old, $at->modify('+1 day')));
        $this->assertTrue($this->belongsAt($birthday, $at));
        $this->assertFalse($this->belongsAt($birthday, $at->modify('-1 year')));
        $this->assertTrue($this->belongsAt($birthday, $at->modify('-1 year +1 day')));
        $this->assertTrue($this->belongsAt($this->rule('registered', 'before', 5), $at));
        $this->assertFalse($this->belongsAt($this->rule('registered', 'within', 5), $at));
    }

    public function testAnyDoesNotOverrideTheWebsiteOrRecordRestriction(): void
    {
        $id = $this->insert('customer_entity', [
            'email' => 'elsewhere@segment.test', 'website_id' => 0, 'store_id' => 0, 'group_id' => 1,
        ]);
        $segment = $this->catalog->prepare(1, 'any', [
            ['field' => 'country', 'operator' => 'eq', 'value' => 'DE'],
            ['field' => 'group', 'operator' => 'eq', 'value' => '1'],
        ]);
        $om = Bootstrap::getObjectManager();
        foreach ([true, false] as $scoped) {
            $share = $this->createStub(Share::class);
            $share->method('isWebsiteScope')->willReturn($scoped);
            $query = $om->create(SegmentQuery::class, ['share' => $share]);
            $this->assertSame(!$scoped, $query->contains($segment, $id));
            $this->assertTrue($query->contains($segment, $this->id));
            $this->assertFalse($query->contains($segment, 999999999));
            $this->assertStringNotContainsString('sales_order', (string) $query->select($segment));
        }
        $de = $this->rule('country', 'eq', 'DE');
        $address = $this->insert('customer_address_entity', ['parent_id' => $this->id, 'country_id' => 'DE']);
        $this->assertFalse($this->query->contains($de, $this->id));
        $this->db->update($this->db->getTableName('customer_entity'), ['default_billing' => $address], [
            'entity_id = ?' => $this->id,
        ]);
        $this->assertTrue($this->query->contains($de, $this->id));
    }

    public function testTheStepWorksOnTheActualAccountOrderOrCartIncludingInsideALoop(): void
    {
        $om = Bootstrap::getObjectManager();
        $factory = $om->get(SimulationContextFactory::class);
        $action = $om->get(CustomerSegment::class);
        $segment = $this->catalog->prepare(1, 'all', [
            ['field' => 'orders', 'operator' => 'gte', 'value' => 1],
        ], 'First order');
        $this->catalog->save($segment);
        $config = ['segment' => $segment->code];
        $order = $this->order([]);
        $cart = $this->insert('quote', ['store_id' => 1, 'customer_id' => $this->id, 'customer_is_guest' => 0]);
        $guest = $this->order(['customer_is_guest' => 1]);
        $other = $this->order(['store_id' => 0]);
        foreach ([
            ['customer', $this->id, true], ['sales_order', $order, true], ['quote', $cart, true],
            ['sales_order', $guest, false], ['sales_order', $other, false],
        ] as [$type, $id, $expected]) {
            $ctx = $factory->create(0, $type, $id, 1, ['customer_id' => $this->id], 'Test');
            $this->assertSame(['is_member' => $expected], $action->execute($ctx, $config)->getOutput());
            $this->assertSame($expected, $action->simulate($ctx, $config)->getOutput()['is_member']);
        }
        $ctx = $factory->create(0, 'none', 0, 1, [], 'Test');
        $ctx->enterItem(0, ['record_type' => 'sales_order', 'entity_id' => $order, 'customer_id' => $this->id]);
        $ctx->setItemEntityId($order);
        $this->assertSame(['is_member' => true], $action->execute($ctx, $config)->getOutput());
        $ctx->setPreviewWebsites([99]);
        $this->assertTrue($action->simulate($ctx, $config)->isFailure());
        $this->catalog->remove($segment->code);
        $this->assertTrue($action->execute($ctx, $config)->isFailure());
    }

    public function testActivationChecksTheSelectedWebsiteAndMissingSegmentsBeforeTheFirstRun(): void
    {
        $segment = $this->catalog->prepare(1, 'all', [
            ['field' => 'birthday', 'operator' => 'today'],
        ], 'Birthdays');
        $this->catalog->save($segment);
        $validator = Bootstrap::getObjectManager()->get(WorkflowValidator::class);
        $definition = json_encode(['schema' => 5, 'entry' => 'check', 'steps' => [
            'check' => [
                'type' => 'action', 'action' => 'data.customer_segment',
                'config' => ['segment' => $segment->code], 'next' => null,
            ],
        ]], JSON_THROW_ON_ERROR);
        $check = static fn (array $websites) => $validator->validate(
            new ValidationSubject($definition, entityType: 'customer', enabled: true, websiteIds: $websites),
            new ValidationContext(ValidationContext::MODE_SYSTEM)
        );
        $this->assertFalse($check([])->hasErrors());
        $this->assertFalse($check([1, 2])->hasErrors());
        $this->assertSame('SEGMENT_UNAVAILABLE', $check([2])->getErrors()[0]->getCode());
        $this->catalog->remove($segment->code);
        $this->assertSame('segment', $check([1])->getErrors()[0]->getField());
    }

    public function testCannotRemoveASegmentWhileAWorkflowUsesIt(): void
    {
        $segment = $this->catalog->prepare(1, 'all', [
            ['field' => 'birthday', 'operator' => 'today'],
        ], 'Birthdays');
        $this->catalog->save($segment);
        $this->assertEquals($segment, $this->catalog->get($segment->code));
        $this->insert('mageos_workflow', [
            'name' => 'Segment test', 'trigger_type' => 'manual', 'trigger_ref' => '', 'entity_type' => 'customer',
            'definition' => json_encode(['segment' => $segment->code], JSON_THROW_ON_ERROR),
        ]);
        $this->expectException(LocalizedException::class);
        $this->catalog->remove($segment->code);
    }

    public function testExistingNamesCannotBeOverwritten(): void
    {
        $rules = [['field' => 'birthday', 'operator' => 'today']];
        $this->catalog->save($this->catalog->prepare(1, 'all', $rules, 'Birthdays'));
        $this->expectException(LocalizedException::class);
        $this->catalog->save($this->catalog->prepare(1, 'any', $rules, 'Birthdays'));
    }

    private function belongsAt(Segment $segment, \DateTimeImmutable $at): bool
    {
        return (bool) $this->db->fetchOne($this->query->select($segment, $this->id, $at));
    }

    private function rule(string $field, string $operator, string|int $value = ''): Segment
    {
        return $this->catalog->prepare(1, 'all', [compact('field', 'operator', 'value')]);
    }

    /** @param array<string,mixed> $fields */
    private function order(array $fields): int
    {
        return $this->insert('sales_order', $fields + [
            'state' => 'processing', 'store_id' => 1, 'customer_id' => $this->id,
            'customer_is_guest' => 0, 'base_total_paid' => 100, 'base_currency_code' => $this->currency,
        ]);
    }

    /** @param array<string,mixed> $fields */
    private function insert(string $table, array $fields): int
    {
        $this->db->insert($this->db->getTableName($table), $fields);
        return (int) $this->db->lastInsertId();
    }
}
