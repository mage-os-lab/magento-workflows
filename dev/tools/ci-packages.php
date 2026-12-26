<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

/**
 * Packages the disposable Magento shop can install from the public repositories.
 *
 * Pass a Magento version such as "2.4.8-p2" or "magento/project-community-edition:2.4.8-p2".
 * Use --excluded for the matching PHPStan paths. Standalone tests always cover every package.
 */
if (!preg_match('/(?:^|:)2\.4\.(\d+)(?:-|$)/', $argv[1] ?? '', $match)) {
    throw new InvalidArgumentException('Expected a Magento 2.4 version.');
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
        default => true,
    };
    if ($available && !$excluded) {
        fwrite(STDOUT, $name . ':@dev' . PHP_EOL);
    } elseif (!$available && $excluded) {
        fwrite(STDOUT, 'src/' . basename(dirname($file)) . PHP_EOL);
    }
}
