<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Action\Customer;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsCustomer\Action\Customer\ClearAttribute;
use MageOS\WorkflowsCustomer\Action\Customer\SetAttribute;
use MageOS\WorkflowsCustomer\Model\CustomerAttributes;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeColumns;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomer;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerMetadata;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerRepository;
use PHPUnit\Framework\TestCase;

/**
 * customer.set_attribute and customer.clear_attribute, with the denylist from
 * the module's real di.xml (docs/10-security.md).
 */
class SetAttributeTest extends TestCase
{
    private const ATTRIBUTES = [
        'taxvat' => ['frontend_label' => 'Tax/VAT Number', 'frontend_input' => 'text', 'user_defined' => false,
            'backend_type' => 'static'],
        'firstname' => ['frontend_label' => 'First Name', 'frontend_input' => 'text', 'required' => true],
        'shop' => ['frontend_label' => 'Favorite shop', 'frontend_input' => 'text'],
        'tier' => ['frontend_label' => 'Tier', 'frontend_input' => 'select',
            'options' => ['' => ' ', '5' => 'Gold', '6' => 'Silver']],
        'interests' => ['frontend_label' => 'Interests', 'frontend_input' => 'multiselect',
            'options' => ['7' => 'Bikes', '8' => 'Boats']],
        'reseller' => ['frontend_label' => 'Reseller', 'frontend_input' => 'boolean'],
        'since' => ['frontend_label' => 'Member since', 'frontend_input' => 'date'],
        'foreign' => ['frontend_label' => 'Read only', 'frontend_input' => 'text'],
    ];

    private FakeCustomer $customer;
    private FakeCustomerRepository $repository;
    private FakeCustomerMetadata $metadata;
    private CustomerAttributes $attributes;

    public function setUp(): void
    {
        $this->customer = new FakeCustomer(['shop', 'tier', 'interests', 'reseller', 'since']);
        $this->repository = new FakeCustomerRepository($this->customer);
        $this->metadata = new FakeCustomerMetadata(self::ATTRIBUTES);
        $this->attributes = new CustomerAttributes(
            $this->metadata,
            new FakeColumns(),
            FakeCustomerMetadata::shippedDenylist()
        );
    }

    public function testDangerousAttributesAreRefusedBeforeAnythingElse(): void
    {
        $denied = FakeCustomerMetadata::shippedDenylist();
        foreach (['password_hash', 'rp_token', 'rp_token_created_at', 'is_active', 'group_id', 'website_id',
            'store_id', 'confirmation', 'email', 'staff_note', 'id', 'lock_expires', 'failures_num'] as $code) {
            $this->assertTrue(in_array($code, $denied, true), $code . ' must be on the shipped list');
        }

        foreach ([...$denied, 'EMAIL', 'Password_Hash', 'profile-color', 'a;b', '{{steps.x}}'] as $code) {
            foreach ($this->actions() as $action) {
                foreach (['execute', 'simulate'] as $method) {
                    $result = $action->$method($this->ctx(), ['attribute_code' => $code, 'value' => 'x']);
                    $this->assertTrue($result->isFailure(), $code);
                    $this->assertFalse($result->isRetryable(), $code);
                }
            }
        }
        $this->assertSame([], $this->metadata->lookedUp);
        $this->assertSame(0, $this->repository->saves);
    }

    public function testBuiltInAttributesUseTheirSetter(): void
    {
        $this->customer->setAddresses([new \stdClass()]);
        $result = $this->set('taxvat', 'DE1');

        $this->assertTrue($result->isSuccess());
        $this->assertSame('DE1', $this->customer->taxvat);
        $this->assertSame(1, $this->repository->saves);
        $this->assertNull($this->repository->savedProfile->getAddresses());
        $this->assertCount(1, $this->customer->getAddresses());
    }

    public function testAnAttributeMagentoIgnoresIsAFailure(): void
    {
        $result = $this->set('foreign', 'x');

        $this->assertTrue($result->isFailure());
        $this->assertSame(0, $this->repository->saves);
    }

    public function testMerchantsCanEnterNames(): void
    {
        $stored = [
            ['tier', 'gold', '5'],
            ['tier', '6', '6'],
            ['interests', 'Boats, bikes', '8,7'],
            ['reseller', 'Yes', '1'],
            ['reseller', 'false', '0'],
            ['since', '24 December 2026', '2026-12-24'],
        ];
        foreach ($stored as [$code, $entered, $expected]) {
            $this->assertTrue($this->set($code, $entered)->isSuccess(), $entered);
            $this->assertSame($expected, $this->customer->custom[$code]);
        }
    }

    public function testValuesThatDoNotFitFailForGood(): void
    {
        foreach ([['tier', 'Platinum'], ['interests', 'Bikes,Cars'], ['reseller', 'maybe'], ['since', 'soon']] as $case) {
            $result = $this->set(...$case);
            $this->assertTrue($result->isFailure(), $case[1]);
            $this->assertFalse($result->isRetryable());
        }
        $this->assertStringContainsString('Gold, Silver', (string)$this->set('tier', 'Platinum')->getError());
        $this->assertSame(0, $this->repository->saves);
    }

    /**
     * MySQL would store the first part, and the step would look like a success.
     */
    public function testATextThatIsTooLongFails(): void
    {
        foreach (['taxvat' => 50, 'shop' => 255] as $code => $max) {
            $result = $this->set($code, str_repeat('ä', $max + 1));
            $this->assertTrue($result->isFailure());
            $this->assertStringContainsString("at most $max characters", (string)$result->getError());
            $this->assertTrue($this->set($code, str_repeat('ä', $max))->isSuccess());
        }
    }

    public function testSameOrNoValueIsSkipped(): void
    {
        $this->set('shop', 'Berlin');
        $this->customer->custom['since'] = '2026-12-24 00:00:00';

        foreach ([['shop', 'Berlin'], ['since', '2026-12-24'], ['shop', ' ']] as $case) {
            $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $this->set(...$case)->getStatus());
        }
        $this->assertSame('Berlin', $this->customer->custom['shop']);
        $this->assertSame(1, $this->repository->saves);
    }

    public function testOnlyTechnicalProblemsAreRetried(): void
    {
        $this->repository->throwOnWrite = new LocalizedException(new Phrase('"Phone" is a required value.'));
        $this->assertFalse($this->set('shop', 'Berlin')->isRetryable());

        $this->repository->throwOnWrite = new \RuntimeException('Deadlock');
        $this->assertTrue($this->set('shop', 'Munich')->isRetryable());
    }

    public function testIncompleteStepsFail(): void
    {
        $action = $this->actions()[0];

        $this->assertTrue($action->execute($this->ctx(), ['value' => 'x'])->isFailure());
        $this->assertTrue($action->execute($this->ctx(), ['attribute_code' => 'shop'])->isFailure());
        $this->assertTrue($this->set('unknown', 'x')->isFailure());
        $this->assertSame(0, $this->repository->saves);
    }

    public function testClears(): void
    {
        $this->customer->custom['tier'] = '5';
        $this->customer->taxvat = 'DE1';

        $this->assertSame('5', $this->clear('tier')->getOutput()['previous_value']);
        $this->assertTrue($this->clear('taxvat')->isSuccess());
        $this->assertSame('', $this->customer->custom['tier']);
        $this->assertSame('', $this->customer->taxvat);

        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $this->clear('tier')->getStatus());
        $this->customer->taxvat = '0';
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $this->clear('taxvat')->getStatus());
        $this->assertTrue($this->clear('firstname')->isFailure(), 'required');
        $this->assertSame(2, $this->repository->saves);
    }

    public function testSimulateChangesNothing(): void
    {
        foreach ($this->actions() as $action) {
            $result = $action->simulate($this->ctx(), ['attribute_code' => 'shop', 'value' => 'Berlin']);
            $this->assertTrue($result->getOutput()['simulated']);
        }
        $this->assertSame([], $this->customer->custom);
        $this->assertSame(0, $this->repository->saves);
    }

    /**
     * @return array{SetAttribute, ClearAttribute}
     */
    private function actions(): array
    {
        return [
            new SetAttribute($this->repository, $this->attributes),
            new ClearAttribute($this->repository, $this->attributes),
        ];
    }

    private function set(string $code, string $value): ActionResultInterface
    {
        return $this->actions()[0]->execute($this->ctx(), ['attribute_code' => $code, 'value' => $value]);
    }

    private function clear(string $code): ActionResultInterface
    {
        return $this->actions()[1]->execute($this->ctx(), ['attribute_code' => $code]);
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 7));
    }
}
