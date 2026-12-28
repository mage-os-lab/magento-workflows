<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

use MageOS\Workflows\Development\ShopPlatform;

// phpcs:ignore Magento2.Security.IncludeFile -- CI selects packages before Composer creates an autoloader.
require __DIR__ . '/ShopPlatform.php';

/**
 * Packages the disposable shop can install from the public repositories.
 *
 * Pass the shop's composer.lock, or a Magento version such as "2.4.8-p2".
 * Use --excluded for the matching PHPStan paths. Standalone tests always cover every package.
 */
$source = $argv[1] ?? '';
$platform = is_file($source) ? ShopPlatform::fromLock($source) : ShopPlatform::fromVersion($source);
$excluded = in_array('--excluded', $argv, true);
$packages = glob(__DIR__ . '/../../src/module-*/composer.json');
if (!$packages) {
    throw new RuntimeException('No workflow packages found.');
}

foreach ($packages as $file) {
    $package = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $name = $package['name'];
    $available = match ($name) {
        // Their upstream modules are not on Packagist yet.
        'mage-os/workflows-b2b', 'mage-os/workflows-gift-card', 'mage-os/workflows-loyalty' => false,
        'mage-os/workflows-ai', 'mage-os/workflows-mago' => $platform->supportsMago(),
        'mage-os/workflows-blog' => PHP_VERSION_ID >= 80200,
        'mage-os/workflows-rma' => PHP_VERSION_ID >= 80300,
        'mage-os/workflows-msi' => $platform->hasMsi,
        default => true,
    };
    if ($available && !$excluded) {
        fwrite(STDOUT, $name . ':@dev' . PHP_EOL);
    } elseif (!$available && $excluded) {
        fwrite(STDOUT, 'src/' . basename(dirname($file)) . PHP_EOL);
    }
}

// The inventory pack runs without MSI, but these classes need its types to be analysed.
if ($excluded && !$platform->hasMsi) {
    fwrite(STDOUT, 'src/module-workflows-inventory/Model/SourceStock.php' . PHP_EOL);
    fwrite(STDOUT, 'src/module-workflows-inventory/Model/Rule/Hydrator/ProductStockAggregateProvider.php' . PHP_EOL);
}
