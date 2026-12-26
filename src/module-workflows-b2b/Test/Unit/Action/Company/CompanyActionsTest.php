<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Test\Unit\Action\Company;

use MageOS\B2BCompany\Api\Data\CompanyExtensionInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\WorkflowsB2b\Action\Company\ChangeStatus;
use MageOS\WorkflowsB2b\Action\Company\ClearField;
use MageOS\WorkflowsB2b\Action\Company\Delete;
use MageOS\WorkflowsB2b\Action\Company\SetField;
use MageOS\WorkflowsB2b\Model\CompanyFields;
use MageOS\WorkflowsB2b\Test\Unit\Stub\CompanyContext;
use MageOS\WorkflowsB2b\Test\Unit\Stub\CompanyTable;
use MageOS\WorkflowsB2b\Test\Unit\Stub\FakeCompany;
use MageOS\WorkflowsB2b\Test\Unit\Stub\FakeCompanyOptions;
use MageOS\WorkflowsB2b\Test\Unit\Stub\FakeCompanyRepository;
use PHPUnit\Framework\TestCase;

class CompanyActionsTest extends TestCase
{
    private FakeCompany $company;
    private FakeCompanyRepository $companies;
    private CompanyFields $fields;

    public function setUp(): void
    {
        $this->company = new FakeCompany();
        $this->companies = new FakeCompanyRepository($this->company);
        $this->fields = new CompanyFields(new CompanyTable(), new FakeCompanyOptions());
    }

    private function set(array $config): ActionResultInterface
    {
        return (new SetField($this->companies, $this->fields, new FakeCompanyOptions()))
            ->execute(new CompanyContext(), $config);
    }

    public function testApprovesACompanyOnce(): void
    {
        $action = new ChangeStatus($this->companies, new FakeCompanyOptions());

        $simulated = $action->simulate(new CompanyContext(), ['status' => 'approved'])->getOutput();
        $this->assertSame('Change the status of Miller Ltd. from "Pending" to "Approved"', $simulated['would']);
        $this->assertSame(1, $this->company->getStatus());

        $result = $action->execute(new CompanyContext(), ['status' => 'approved']);
        $this->assertSame(2, $this->company->getStatus());
        $this->assertSame('pending', $result->getOutput()['previous_status']);
        $again = $action->execute(new CompanyContext(), ['status' => 'approved']);
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $again->getStatus());
        $this->assertSame(1, $this->companies->saves);
    }

    public function testRefusesUnknownStatusesAndCompanies(): void
    {
        $action = new ChangeStatus($this->companies, new FakeCompanyOptions());

        $this->assertTrue($action->execute(new CompanyContext(), ['status' => '2'])->isFailure());

        $this->expectException(MissingRecordException::class);
        $action->execute(new CompanyContext(8), ['status' => 'approved']);
    }

    public function testSetsAndClearsAField(): void
    {
        $this->assertSame('net_30', $this->set(['field' => 'payment_terms', 'value' => 'net_30'])->getOutput()['value']);
        $this->assertSame('net_30', $this->company->getData('payment_terms'));

        $clear = new ClearField($this->companies, $this->fields);
        $this->assertSame(
            'net_30',
            $clear->execute(new CompanyContext(), ['field' => 'payment_terms'])->getOutput()['previous_value']
        );
        $this->assertNull($this->company->getData('payment_terms'));
        $again = $clear->execute(new CompanyContext(), ['field' => 'payment_terms']);
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $again->getStatus());
        $this->assertTrue($clear->execute(new CompanyContext(), ['field' => 'name'])->isFailure());
    }

    public function testShowsTheNameOfACustomerGroup(): void
    {
        $result = $this->set(['field' => 'customer_group_id', 'customer_group_id' => '2', 'value' => 'left over']);

        $this->assertSame('Wholesale', $result->getOutput()['value']);
        $this->assertSame('2', $this->company->getData('customer_group_id'));
        $this->assertTrue($this->set(['field' => 'customer_group_id', 'customer_group_id' => '99'])->isFailure());
    }

    public function testRefusesValuesTheFieldCannotHold(): void
    {
        foreach ([
            ['field' => 'email', 'value' => 'nobody'],
            ['field' => 'payment_terms', 'value' => str_repeat('x', 33)],
            ['field' => 'credit_limit', 'value' => 'a lot'],
            ['field' => 'credit_limit', 'value' => '100000000'],
            ['field' => 'priority', 'value' => '-1'],
            ['field' => 'priority', 'value' => '65536'],
            ['field' => 'priority', 'value' => '1.5'],
            ['field' => 'balance_days', 'value' => '2147483648'],
            ['field' => 'review_on', 'value' => 'soon'],
            ['field' => 'vat_id', 'value' => 'DE1'],
            ['field' => 'status', 'value' => '2'],
            ['field' => 'entity_id', 'value' => '1'],
            ['field' => 'name', 'value' => ''],
        ] as $config) {
            $result = $this->set($config);
            $this->assertTrue($result->isFailure(), $config['field']);
            $this->assertFalse($result->isRetryable(), $config['field']);
        }
        $this->assertSame(0, $this->companies->saves);
    }

    public function testAcceptsNumbersAndDatesTheFieldCanHold(): void
    {
        foreach ([
            ['field' => 'credit_limit', 'value' => '99999999.5'],
            ['field' => 'priority', 'value' => '65535'],
            ['field' => 'balance_days', 'value' => '-30.0000'],
            ['field' => 'review_on', 'value' => '2026-12-31'],
        ] as $config) {
            $this->assertTrue($this->set($config)->isSuccess(), $config['field']);
        }
        $clear = (new ClearField($this->companies, $this->fields))->execute(new CompanyContext(), ['field' => 'vat_id']);
        $this->assertTrue($clear->isFailure(), 'A field that is gone is not empty');
    }

    /**
     * module-b2b-company-graphql writes the extension attribute back into the column when saving
     */
    public function testChangesTheExtensionAttributeOfAnAddedFieldToo(): void
    {
        $extension = new class () implements CompanyExtensionInterface {
            public ?string $rating = 'B';

            public function getInternalRating()
            {
                return $this->rating;
            }

            public function setInternalRating($internalRating)
            {
                $this->rating = $internalRating;
                return $this;
            }

            public function getPoReference()
            {
                return null;
            }

            public function setPoReference($poReference)
            {
                return $this;
            }
        };
        $this->company->setData('extension', $extension);

        $this->assertTrue($this->set(['field' => 'internal_rating', 'value' => 'A'])->isSuccess());
        $this->assertSame('A', $extension->rating);
    }

    public function testOffersTheFieldsOtherModulesAdded(): void
    {
        $this->assertSame(
            [
                'name', 'email', 'payment_terms', 'customer_group_id', 'internal_rating', 'credit_limit',
                'priority', 'balance_days', 'review_on',
            ],
            array_keys($this->fields->getFields())
        );
        $this->assertSame('Internal Rating', $this->fields->getExtraFields()['internal_rating']);
        $form = (new ClearField($this->companies, $this->fields))->getConfigForm();
        $this->assertFalse(in_array('name', array_column($form[0]['options'], 'value'), true));
    }

    public function testDeletesOnlyWithAConfirmation(): void
    {
        $action = new Delete($this->companies);

        $this->assertSame('MageOS_Workflows::action_company_delete', $action->getAclResource());
        $this->assertTrue($action->execute(new CompanyContext(), [])->isFailure());
        $this->assertTrue($action->simulate(new CompanyContext(), ['confirm' => '1'])->isSuccess());
        $this->assertNotNull($this->companies->company);

        $this->assertSame('Miller Ltd.', $action->execute(new CompanyContext(), ['confirm' => '1'])->getOutput()['name']);
        $this->assertNull($this->companies->company);
        $again = $action->execute(new CompanyContext(), ['confirm' => '1']);
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $again->getStatus());
    }

    public function testADatabaseProblemIsTriedAgain(): void
    {
        $this->companies->throwOnSave = new \RuntimeException('Lock wait timeout');

        $this->assertTrue($this->set(['field' => 'payment_terms', 'value' => 'net_30'])->isRetryable());
    }
}
