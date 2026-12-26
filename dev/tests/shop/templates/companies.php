<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

use MageOS\B2BCompany\Api\CompanyRepositoryInterface;
use MageOS\B2BCompany\Api\Data\CompanyInterface;
use MageOS\B2BCompany\Model\Company;

/** @var int[] $statuses \MageOS\B2BCompany\Model\CompanyStatus */
$statuses = ['pending' => 1, 'approved' => 2, 'rejected' => 3, 'blocked' => 4];
$company = static function (Shop $shop, string $status = 'pending') use ($statuses): CompanyInterface {
    $company = $shop->om->create(Company::class);
    $company->setName(uniqid('Miller Ltd. '));
    $company->setEmail(uniqid('office-') . '@example.com');
    $company->setStatus($statuses[$status]);
    $company->setWebsiteId(1);
    return $shop->om->get(CompanyRepositoryInterface::class)->save($company);
};
$setStatus = static function (Shop $shop, CompanyInterface $company, string $status) use ($statuses): void {
    $repository = $shop->om->get(CompanyRepositoryInterface::class);
    $company = $repository->get((int) $company->getEntityId());
    $company->setStatus($statuses[$status]);
    $repository->save($company);
};

return [
    'new-company-alert' => ['try' => function (Shop $shop) use ($company, $setStatus): void {
        $new = $company($shop);
        $shop->deliver();
        $shop->assertMail(Shop::TEAM, 'New company: ' . $new->getName(), 'Email: ' . $new->getEmail(), 'Website: Main', 'Status: Pending');
        $shop->forgetMessages();
        $setStatus($shop, $new, 'approved');
        $shop->deliver();
        $shop->assertNoMail(Shop::TEAM, 'New company');
    }],

    'invite-approved-companies' => ['try' => function (Shop $shop) use ($company, $setStatus): void {
        $approved = $company($shop);
        $rejected = $company($shop);
        $unblocked = $company($shop, 'blocked');
        $setStatus($shop, $approved, 'approved');
        $setStatus($shop, $rejected, 'rejected');
        $setStatus($shop, $unblocked, 'approved');
        $shop->deliver();
        $shop->assertMail($approved->getEmail(), 'invited', $approved->getName(), 'Accept the invitation');
        $shop->assertNoMail($rejected->getEmail(), 'invited');
        $shop->assertNoMail($unblocked->getEmail(), 'invited');
        $role = $shop->value('SELECT role_code FROM {company_member} WHERE company_id = ?', [$approved->getEntityId()]);
        $shop->assert($role === 'admin', 'The contact got the role ' . json_encode($role));
    }],

    'companies-waiting-for-approval' => ['try' => function (Shop $shop) use ($company): void {
        $waiting = $company($shop);
        $new = $company($shop);
        $approved = $company($shop, 'approved');
        foreach ([$waiting, $approved] as $old) {
            $shop->makeOlder('company', (int) $old->getEntityId(), '2 days');
        }
        $shop->runSchedule();
        $shop->assertMail(
            Shop::TEAM,
            'Companies waiting for your approval: ',
            $waiting->getName() . ' | ' . $waiting->getEmail() . ' | ' . $shop->dayOf($shop->ago('2 days'))
        );
        $text = implode(array_column(Mailbox::$mails, 'text'));
        foreach ([$new, $approved] as $other) {
            $shop->assert(!str_contains($text, $other->getName()), 'It lists a company that is not waiting.');
        }
    }],
];
