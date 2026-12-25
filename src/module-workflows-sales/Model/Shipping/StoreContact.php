<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Shipping;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\User\Model\User;
use Magento\User\Model\UserFactory;

/**
 * Magento prints the signed-in admin as the sender on a shipping label. Nobody
 * is signed in when a workflow runs, so the store's general contact steps in.
 * Never starts a session.
 */
class StoreContact extends Session
{
    /**
     * @var int|null
     */
    private ?int $storeId = null;

    /**
     * @param UserFactory $userFactory
     * @param ScopeConfigInterface $scopeConfig
     */
    // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod
    public function __construct(
        private readonly UserFactory $userFactory,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
        // The parent constructor would open an admin session
    }

    /**
     * Take the contact of this store
     *
     * @param int $storeId
     * @return void
     */
    public function setStoreId(int $storeId): void
    {
        $this->storeId = $storeId;
    }

    /**
     * The store's contact in the shape of an admin user
     *
     * @return User
     */
    public function getUser(): User
    {
        $store = $this->config('general/store_information/name');
        $name = preg_split('/\s+/', $this->config('trans_email/ident_general/name') ?: $store, 2);

        return $this->userFactory->create()
            ->setFirstName((string)$name[0])
            ->setLastName((string)($name[1] ?? $store))
            ->setEmail($this->config('trans_email/ident_general/email'));
    }

    /**
     * Read a setting of the store
     *
     * @param string $path
     * @return string
     */
    private function config(string $path): string
    {
        return trim((string)$this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $this->storeId));
    }
}
