<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Customer\Api\Data;

/**
 * Standalone-runner shim, see README.md. Only what customer actions read.
 */
interface AttributeMetadataInterface
{
    public function getAttributeCode();

    public function getBackendType();

    public function getFrontendInput();

    public function getFrontendLabel();

    public function getOptions();

    public function isRequired();

    public function isUserDefined();
}
