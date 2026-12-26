<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

/**
 * Packages the disposable shop can install from the public repositories.
 *
 * Pass the shop's composer.lock, or a Magento version such as "2.4.8-p2".
 * Use --excluded for the matching PHPStan paths. Standalone tests always cover every package.
 */
$source = $argv[1] ?? '';
$hasMsi = true;
if (is_file($source)) {
    // Both Mage-OS editions replace magento/framework. Minimal does not replace the Community product.
    $lock = json_decode((string) file_get_contents($source), true, 512, JSON_THROW_ON_ERROR);
    $installed = array_column($lock['packages'] ?? [], null, 'name');
    $framework = $installed['magento/framework']['version']
        ?? $installed['mage-os/framework']['replace']['magento/framework'] ?? '';
    if (!preg_match('/^103\.0\.(\d+)(?:-|$)/', $framework, $match)) {
        throw new RuntimeException('Cannot determine the Magento 2.4 framework version from ' . $source);
    }
    // Keep Minimal's stock implementation. Its shop doesn't include multi-source inventory or pickup.
    $hasMsi = isset($installed['magento/inventory-metapackage']) || isset($installed['mage-os/inventory-metapackage']);
} elseif (!preg_match('/(?:^|:)2\.4\.(\d+)(?:-|$)/', $source, $match)) {
    throw new InvalidArgumentException('Expected a shop composer.lock or a Magento 2.4 version.');
}
$patch = (int) $match[1];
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
        'mage-os/workflows-ai', 'mage-os/workflows-mago' => $patch >= 8 && PHP_VERSION_ID >= 80200,
        'mage-os/workflows-blog' => PHP_VERSION_ID >= 80200,
        'mage-os/workflows-rma' => PHP_VERSION_ID >= 80300,
        'mage-os/workflows-msi' => $hasMsi,
        default => true,
    };
    if ($available && !$excluded) {
        fwrite(STDOUT, $name . ':@dev' . PHP_EOL);
    } elseif (!$available && $excluded) {
        fwrite(STDOUT, 'src/' . basename(dirname($file)) . PHP_EOL);
    }
}
