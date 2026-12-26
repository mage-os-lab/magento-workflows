<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Test\Integration;

use Magento\TestFramework\Mail\Template\TransportBuilderMock;
use MageOS\B2BCompany\Api\CompanyMemberManagementInterface;
use MageOS\B2BCompany\Api\CompanyMemberRepositoryInterface;
use MageOS\B2BCompany\Api\CompanyRepositoryInterface;
use MageOS\B2BCompany\Api\Data\CompanyInterface;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * A company from its registration to the first member
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class CompanyTest extends TestCase
{
    use RunsWorkflows;

    protected function setUp(): void
    {
        $this->needsModule('MageOS_B2BCompany');
        $this->holdQueue();
    }

    public function testANewCompanyIsApprovedAndTheNextWorkflowInvitesSomebody(): void
    {
        $approve = $this->workflow('company.created', 'company', [
            ['company.set_field', ['field' => 'payment_terms', 'value' => 'net_30']],
            ['company.change_status', ['status' => 'approved']],
        ], $this->condition('MageOS\WorkflowsB2b\Model\Rule\Condition\Company', 'status', '==', 'pending'));
        $invite = $this->workflow('company.status_changed', 'company', [
            ['company.invite_member', ['email' => '{{ trigger.email }}', 'role' => 'buyer']],
        ]);
        $member = $this->workflow('company.member_added', 'company', [
            ['flow.log', ['message' => '{{ trigger.member.email }}, {{ trigger.member.status }}, {{ trigger.name }}']],
        ]);
        $companyId = $this->save(1);
        $this->work();

        self::assertSame(['complete', ['complete', 'complete']], $this->outcome($approve));
        $company = $this->companies()->get($companyId);
        self::assertSame([2, 'net_30'], [(int) $company->getStatus(), $company->getPaymentTerms()]);
        self::assertSame(['complete', ['complete']], $this->outcome($invite));
        self::assertSame('pending', $this->onlyRun($invite)['trigger']['from_status']);
        $mail = $this->om()->get(TransportBuilderMock::class)->getSentMessage();
        self::assertSame('office@example.com', $mail->getTo()[0]->getEmail());
        self::assertSame('office@example.com, Invited, Miller Ltd.', $this->onlyRun($member)['output']['message']);
    }

    public function testAnObjectThatIsSavedAgainKnowsWhatChanged(): void
    {
        $status = $this->workflow('company.status_changed', 'company', [
            ['flow.log', ['message' => '{{ trigger.from_status }} to {{ trigger.status }}']],
        ]);
        $role = $this->workflow('company.member_role_changed', 'company', [
            ['flow.log', ['message' => '{{ trigger.member.previous_role }} to {{ trigger.member.role }}']],
        ]);
        $company = $this->companies()->get($this->save(1));
        foreach ([2, 4] as $number) {
            $this->companies()->save($company->setStatus($number));
            $this->work();
        }
        $member = $this->om()->get(CompanyMemberManagementInterface::class)
            ->invite((int) $company->getEntityId(), 'jane@example.com');
        $this->om()->get(CompanyMemberRepositoryInterface::class)->save($member->setRoleCode('admin'));
        $this->work();

        self::assertSame(
            ['pending to approved', 'approved to blocked'],
            array_map('strtolower', array_column(array_column($this->runs($status), 'output'), 'message'))
        );
        self::assertSame('Buyer to Admin', $this->onlyRun($role)['output']['message']);
    }

    public function testStepsThatCantDoTheirJobSaySo(): void
    {
        $steps = [
            'status' => ['company.change_status', ['status' => 'golden']],
            'field' => ['company.set_field', ['field' => 'email', 'value' => 'nobody']],
            'email' => ['company.invite_member', ['email' => '{{ trigger.member.role }}', 'role' => 'buyer']],
        ];
        $ids = array_map(fn (array $step): int => $this->workflow('company.member_added', 'company', [
            $step,
            ['flow.log', ['message' => 'Done']],
        ]), $steps);
        $same = $this->workflow('company.member_added', 'company', [
            ['company.change_status', ['status' => 'approved']],
            ['flow.log', ['message' => 'Done']],
        ]);
        $companyId = $this->save(2);
        $this->om()->get(CompanyMemberManagementInterface::class)->invite($companyId, 'jane@example.com');
        $this->work();

        foreach ($ids as $name => $id) {
            self::assertSame(['failed', ['failed']], $this->outcome($id), $name);
            self::assertNotSame('', $this->onlyRun($id)['error'], $name);
        }
        self::assertSame(['complete', ['skipped', 'complete']], $this->outcome($same));
        self::assertSame(2, (int) $this->companies()->get($companyId)->getStatus());
    }

    private function save(int $status): int
    {
        $company = $this->om()->create(CompanyInterface::class)
            ->setName('Miller Ltd.')
            ->setEmail('office@example.com')
            ->setWebsiteId(1)
            ->setStatus($status);
        return (int) $this->companies()->save($company)->getEntityId();
    }

    private function companies(): CompanyRepositoryInterface
    {
        return $this->om()->get(CompanyRepositoryInterface::class);
    }
}
