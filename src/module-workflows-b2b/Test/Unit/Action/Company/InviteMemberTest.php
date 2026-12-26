<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Test\Unit\Action\Company;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Store\Model\App\Emulation;
use MageOS\B2BCompany\Api\CompanyMemberManagementInterface;
use MageOS\B2BCompany\Api\CompanyMemberRepositoryInterface;
use MageOS\B2BCompany\Api\Data\CompanyMemberInterface;
use MageOS\B2BCompany\Model\CompanyMember;
use MageOS\B2BCompany\Model\Invite\InviteNotifier;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Test\Unit\Stub\StubStoreManager;
use MageOS\WorkflowsB2b\Action\Company\InviteMember;
use MageOS\WorkflowsB2b\Model\CompanyData;
use MageOS\WorkflowsB2b\Test\Unit\Stub\CompanyContext;
use MageOS\WorkflowsB2b\Test\Unit\Stub\FakeCompany;
use MageOS\WorkflowsB2b\Test\Unit\Stub\FakeCompanyOptions;
use MageOS\WorkflowsB2b\Test\Unit\Stub\FakeCompanyRepository;
use MageOS\Workflows\Test\Unit\Stub\FakeOnceGuard;
use PHPUnit\Framework\TestCase;

class InviteMemberTest extends TestCase
{
    /** @var \ArrayObject<int, string> what happened, in order */
    private \ArrayObject $log;
    private ?array $knownMember = null;
    private ?\Exception $mailProblem = null;
    private FakeOnceGuard $onceGuard;

    public function setUp(): void
    {
        $this->log = new \ArrayObject();
        $this->onceGuard = new FakeOnceGuard();
    }

    private function invite(array $config, string $method = 'execute'): ActionResultInterface
    {
        $member = new class () extends CompanyMember {
            public function __construct()
            {
                $this->_data = ['member_id' => 12];
            }
        };
        $data = new class ($this->knownMember) extends CompanyData {
            public function __construct(private readonly ?array $member)
            {
            }

            public function findMember(int $companyId, string $email): ?array
            {
                return $this->member;
            }

            public function getCompany(int $companyId): ?array
            {
                return ['store_id' => 3];
            }
        };
        $management = new class ($member, $this->log) implements CompanyMemberManagementInterface {
            public function __construct(private readonly CompanyMember $member, private readonly \ArrayObject $log)
            {
            }

            public function invite(
                int $companyId,
                string $email,
                string $roleCode = CompanyMemberInterface::ROLE_BUYER
            ): CompanyMemberInterface {
                $this->log->append("invite $email as $roleCode to $companyId");
                return $this->member;
            }

            public function generateInviteToken(CompanyMemberInterface $member): string
            {
                return 'secret token';
            }

            public function acceptInvite(int $memberId, string $token, int $customerId): CompanyMemberInterface
            {
                throw new \BadMethodCallException(__METHOD__);
            }
        };
        $members = new class ($member) implements CompanyMemberRepositoryInterface {
            public function __construct(private readonly CompanyMember $member)
            {
            }

            public function get(int $memberId): CompanyMemberInterface
            {
                return $this->member;
            }

            public function save(CompanyMemberInterface $member): CompanyMemberInterface
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function getList(SearchCriteriaInterface $searchCriteria): SearchResultsInterface
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function delete(CompanyMemberInterface $member): bool
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function deleteById(int $memberId): bool
            {
                throw new \BadMethodCallException(__METHOD__);
            }
        };
        $notifier = new class ($this->log, $this->mailProblem) extends InviteNotifier {
            public function __construct(private readonly \ArrayObject $log, private readonly ?\Exception $problem)
            {
            }

            public function send(CompanyMemberInterface $member, string $token): void
            {
                if ($this->problem !== null) {
                    throw $this->problem;
                }
                $this->log->append('mail');
            }
        };
        $emulation = new class ($this->log) extends Emulation {
            public function __construct(private readonly \ArrayObject $log)
            {
            }

            public function startEnvironmentEmulation($storeId, $area = 'frontend', $force = false)
            {
                $this->log->append("store $storeId");
            }

            public function stopEnvironmentEmulation()
            {
                $this->log->append('stop');
                return $this;
            }
        };
        return (new InviteMember(
            new FakeCompanyRepository(new FakeCompany()),
            $data,
            new FakeCompanyOptions(),
            $management,
            $members,
            $notifier,
            $this->onceGuard,
            $emulation,
            new StubStoreManager()
        ))->$method(new CompanyContext(), $config);
    }

    public function testInvitesInTheShopOfTheCompanyAndOnlyOnce(): void
    {
        $result = $this->invite(['email' => 'jane@example.com', 'role' => 'admin']);

        $this->assertSame(['email' => 'jane@example.com', 'member_id' => 12], $result->getOutput());
        $expected = ['invite jane@example.com as admin to 7', 'store 3', 'mail', 'stop'];
        $this->assertSame($expected, $this->log->getArrayCopy());
        $this->assertFalse(str_contains((string) json_encode($result->getOutput()), 'token'));

        $again = $this->invite(['email' => 'jane@example.com', 'role' => 'admin']);
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $again->getStatus());
        $this->assertSame($expected, $this->log->getArrayCopy());
    }

    public function testSendsAnOpenInvitationAgain(): void
    {
        $this->knownMember = ['entity_id' => 12, 'status' => 'invited'];

        $this->assertTrue($this->invite(['email' => 'jane@example.com'])->isSuccess());
        $this->assertSame(['store 3', 'mail', 'stop'], $this->log->getArrayCopy());
    }

    public function testLeavesMembersAlone(): void
    {
        foreach (['active' => 'skipped', 'disabled' => 'failure'] as $status => $expected) {
            $this->knownMember = ['entity_id' => 12, 'status' => $status];
            $result = $this->invite(['email' => 'jane@example.com']);
            $this->assertSame($expected, $result->getStatus(), $status);
        }
        $this->assertSame([], $this->log->getArrayCopy());
    }

    public function testAMailProblemIsTriedAgain(): void
    {
        $this->mailProblem = new \RuntimeException('No connection');
        $this->assertTrue($this->invite(['email' => 'jane@example.com'])->isRetryable());
        $this->assertSame('stop', $this->log[2]);

        $this->mailProblem = null;
        $this->assertTrue($this->invite(['email' => 'jane@example.com'])->isSuccess());
    }

    public function testChecksTheSettings(): void
    {
        $this->assertTrue($this->invite([])->isFailure());
        $this->assertTrue($this->invite(['email' => 'jane'])->isFailure());
        $this->assertTrue($this->invite(['email' => 'jane@example.com', 'role' => 'owner'])->isFailure());
        $this->assertSame(
            'Invite jane@example.com to Miller Ltd.',
            $this->invite(['email' => 'jane@example.com'], 'simulate')->getOutput()['would']
        );
        $this->assertSame([], $this->log->getArrayCopy());
    }
}
