<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Action\Company;

use Magento\Framework\App\Area;
use Magento\Framework\Exception\MailException;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\B2BCompany\Api\CompanyMemberManagementInterface;
use MageOS\B2BCompany\Api\CompanyMemberRepositoryInterface;
use MageOS\B2BCompany\Api\CompanyRepositoryInterface;
use MageOS\B2BCompany\Api\Data\CompanyInterface;
use MageOS\B2BCompany\Api\Data\CompanyMemberInterface;
use MageOS\B2BCompany\Model\Invite\InviteNotifier;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsB2b\Model\CompanyData;
use MageOS\WorkflowsB2b\Model\CompanyOptions;
use MageOS\Workflows\Model\Action\OnceGuard;

/**
 * company.invite_member: sends the email that gives somebody access to a
 * company. Whoever has been invited already gets the email again.
 */
class InviteMember extends AbstractCompanyAction implements SummarizesResultInterface
{
    public function __construct(
        CompanyRepositoryInterface $companyRepository,
        private readonly CompanyData $companyData,
        private readonly CompanyOptions $options,
        private readonly CompanyMemberManagementInterface $memberManagement,
        private readonly CompanyMemberRepositoryInterface $memberRepository,
        private readonly InviteNotifier $inviteNotifier,
        private readonly OnceGuard $onceGuard,
        private readonly Emulation $emulation,
        private readonly StoreManagerInterface $storeManager
    ) {
        parent::__construct($companyRepository);
    }

    public function getCode(): string
    {
        return 'company.invite_member';
    }

    public function getLabel(): string
    {
        return (string) __('Send Company Invitation');
    }

    public function getDescription(): string
    {
        return (string) __('Emails somebody a link that makes them a member of the company.');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'email',
                'label' => (string) __('Email address'),
                'type' => 'text',
                'format' => 'emails',
                'required' => true,
                'default' => '{{ trigger.email }}',
                'help' => (string) __('People who were invited before get the same invitation again.'),
            ],
            [
                'name' => 'role',
                'label' => (string) __('Role'),
                'type' => 'select',
                'required' => false,
                'default' => CompanyMemberInterface::ROLE_BUYER,
                'options' => $this->options->getRoles(),
                'help' => (string) __('For new members. Somebody who was invited before keeps their role.'),
            ],
        ];
    }

    public function getOutputFields(): array
    {
        return [
            'email' => (string) __('Email address'),
            'member_id' => (string) __('Member ID'),
        ];
    }

    public function summarizeResult(array $output): string
    {
        return empty($output['email']) ? '' : (string) __('Invitation to %1', $output['email']);
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$company, $email, $memberId] = $prepared;
        if (!$this->onceGuard->claim($ctx, $this->stepKey($ctx))) {
            return ActionResult::skipped((string) __('This step already sent the invitation'));
        }
        try {
            $member = $memberId !== null
                ? $this->memberRepository->get($memberId)
                : $this->memberManagement->invite(
                    (int) $company->getEntityId(),
                    $email,
                    $this->stringConfig($config, 'role', CompanyMemberInterface::ROLE_BUYER)
                );
            $this->send($member, (int) $company->getEntityId());
        } catch (\Exception $e) {
            $this->onceGuard->release($ctx, $this->stepKey($ctx));
            $error = (string) __('The invitation couldn\'t be sent: %1', $e->getMessage());
            // The mail server may be back later
            return $e instanceof MailException ? ActionResult::failure($error, true) : $this->saveFailed($error, $e);
        }
        return ActionResult::success(['email' => $email, 'member_id' => (int) $member->getMemberId()]);
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);

        return $prepared instanceof ActionResult
            ? $prepared
            : $this->simulated((string) __('Invite %1 to %2', $prepared[1], $prepared[0]->getName()));
    }

    /**
     * @param array<string, mixed> $config
     * @return array{0: CompanyInterface, 1: string, 2: int|null}|ActionResult the company, the address
     *     and the member if they were invited before
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $email = $this->stringConfig($config, 'email');
        if ($email === null) {
            return $this->missingConfig('email');
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ActionResult::failure((string) __('"%1" is not an email address.', $email));
        }
        $role = $this->stringConfig($config, 'role', CompanyMemberInterface::ROLE_BUYER);
        if (!in_array($role, array_column($this->options->getRoles(), 'value'), true)) {
            return ActionResult::failure((string) __('There is no role "%1".', $role));
        }
        $company = $this->loadCompany($ctx);
        $member = $this->companyData->findMember((int) $company->getEntityId(), $email);
        if ($member !== null && $member['status'] !== 'invited') {
            return $member['status'] === 'active'
                ? ActionResult::skipped((string) __('%1 is already a member of %2', $email, $company->getName()))
                : ActionResult::failure((string) __(
                    '%1 was disabled as a member of %2, so nobody can invite them.',
                    $email,
                    $company->getName()
                ));
        }
        return [$company, $email, $member['entity_id'] ?? null];
    }

    /**
     * The link has to lead to the shop of the company, not to the one of the queue
     */
    private function send(CompanyMemberInterface $member, int $companyId): void
    {
        $storeId = (int) ($this->companyData->getCompany($companyId)['store_id'] ?? 0)
            ?: (int) $this->storeManager->getDefaultStoreView()?->getId();
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            $this->inviteNotifier->send($member, $this->memberManagement->generateInviteToken($member));
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }
}
