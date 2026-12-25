<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\User\Model;

/**
 * Standalone-runner shim, see README.md.
 */
class User
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function setFirstName($name)
    {
        $this->data['firstname'] = $name;
        return $this;
    }

    public function getFirstName()
    {
        return $this->data['firstname'] ?? null;
    }

    public function setLastName($name)
    {
        $this->data['lastname'] = $name;
        return $this;
    }

    public function getLastName()
    {
        return $this->data['lastname'] ?? null;
    }

    public function setEmail($email)
    {
        $this->data['email'] = $email;
        return $this;
    }

    public function getEmail()
    {
        return $this->data['email'] ?? null;
    }
}
