<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

/**
 * Print the local requirements for an unreleased suite. Composer only honours stability flags
 * in the shop's root manifest, including for the packages that the suite itself requires.
 *
 * Run from an installed shop. Pass --without-mago to leave both AI packages out.
 */
use MageOS\Workflows\Development\ShopPlatform;

// phpcs:ignore Magento2.Security.IncludeFile -- Standalone CLI reads the lock before Workflows is installed.
require __DIR__ . '/ShopPlatform.php';

$options = array_slice($argv, 1);
if ($options !== [] && $options !== ['--without-mago']) {
    throw new InvalidArgumentException('Usage: php suite-packages.php [--without-mago]');
}

$platform = ShopPlatform::fromLock('composer.lock');
if ($platform->patch < 5) {
    throw new RuntimeException('Workflows needs Magento 2.4.5 or later.');
}

$local = [];
foreach (glob(__DIR__ . '/../../src/*/composer.json') as $file) {
    $package = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $local[$package['name']] = $package['require'] ?? [];
}

$pending = ['mage-os/workflows-suite'];
if (!$options && $platform->supportsMago()) {
    $pending[] = 'mage-os/workflows-mago';
}
$selected = [];
while ($pending) {
    $name = array_pop($pending);
    if (isset($selected[$name])) {
        continue;
    }
    if (!isset($local[$name]) || !preg_match('~^mage-os/[a-z0-9-]+$~D', $name)) {
        throw new RuntimeException('Expected a local Mage-OS package. Check the Workflows checkout.');
    }
    $selected[$name] = true;
    foreach (array_intersect_key($local[$name], $local) as $dependency => $_) {
        $pending[] = $dependency;
    }
}
ksort($selected);
foreach (array_keys($selected) as $name) {
    fwrite(STDOUT, $name . ':@dev' . PHP_EOL);
}
