<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Framework\Mail;

/** Standalone-runner shim; see dev/tests/shims/README.md */
interface TransportInterface
{
    /**
     * @return void
     */
    public function sendMessage();

    /**
     * @return object
     */
    public function getMessage();
}
