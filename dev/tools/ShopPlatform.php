<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Development;

use InvalidArgumentException;
use RuntimeException;

/**
 * Read the installed framework, including the replacement in both Mage-OS editions.
 */
class ShopPlatform
{
    private function __construct(
        public readonly int $patch,
        public readonly bool $hasMsi,
        private readonly string $php
    ) {
    }

    public static function fromLock(string $file): self
    {
        if (!is_file($file)) {
            throw new InvalidArgumentException('Run this from a shop with a composer.lock file.');
        }
        $lock = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $installed = array_column($lock['packages'] ?? [], null, 'name');
        $framework = $installed['magento/framework']['version']
            ?? $installed['mage-os/framework']['replace']['magento/framework'] ?? '';
        if (!preg_match('/^103\.0\.(\d+)(?:-|$)/', $framework, $match)) {
            throw new RuntimeException('Cannot determine the Magento 2.4 framework version from ' . $file);
        }
        $hasMsi = isset($installed['magento/inventory-metapackage']) || isset($installed['mage-os/inventory-metapackage']);

        return new self((int) $match[1], $hasMsi, $lock['platform-overrides']['php'] ?? PHP_VERSION);
    }

    public static function fromVersion(string $version): self
    {
        if (!preg_match('/(?:^|:)2\.4\.(\d+)(?:-|$)/', $version, $match)) {
            throw new InvalidArgumentException('Expected a shop composer.lock or a Magento 2.4 version.');
        }
        return new self((int) $match[1], true, PHP_VERSION);
    }

    public function supportsMago(): bool
    {
        return $this->patch >= 8 && PHP_VERSION_ID >= 80200 && version_compare($this->php, '8.2', '>=');
    }
}
