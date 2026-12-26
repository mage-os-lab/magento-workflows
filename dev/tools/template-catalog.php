<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

/**
 * Writes the tables of src/module-workflows-templates/CATALOG.md from the template files.
 *
 *   php dev/tools/template-catalog.php          write the file
 *   php dev/tools/template-catalog.php --check  exit 1 if it is out of date
 *
 * Needs no Magento. Everything above the marker in CATALOG.md is written by hand and stays.
 */

const MARKER = "<!-- Written by dev/tools/template-catalog.php, don't edit below this line. -->";
const DAYS = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

$root = dirname(__DIR__, 2);
$file = $root . '/src/module-workflows-templates/CATALOG.md';

// The gallery decides the order of the topics
preg_match(
    '/const TOPICS = \[(.*?)\];/s',
    (string) file_get_contents($root . '/src/module-workflows-admin-ui/Block/Adminhtml/Template/Index.php'),
    $match
);
preg_match_all("/'([^']+)'/", $match[1] ?? '', $match);
$topics = array_fill_keys($match[1], []);

$triggers = [];
foreach (glob($root . '/src/*/etc/workflow_triggers.xml') ?: [] as $path) {
    foreach (simplexml_load_file($path)->xpath('//trigger') as $trigger) {
        $triggers[(string) $trigger['event']] = (string) $trigger['label'];
    }
}

$packages = [];
foreach (glob($root . '/src/*/etc/module.xml') ?: [] as $path) {
    $composer = json_decode((string) file_get_contents(dirname($path, 2) . '/composer.json'), true);
    $packages[(string) simplexml_load_file($path)->module['name']] = $composer['name'];
}

$start = static function (array $workflow) use ($triggers): string {
    if ($workflow['trigger_type'] === 'manual') {
        return 'By hand, from the list of records';
    }
    if ($workflow['trigger_type'] === 'event') {
        return $triggers[$workflow['trigger_ref']] ?? '`' . $workflow['trigger_ref'] . '`';
    }
    $rule = json_decode((string) $workflow['trigger_ref'], true)['rules'][0] ?? null;
    $days = $rule['days'] ?? [];
    return match ($rule['every'] ?? '') {
        'hour' => 'Every hour',
        'day' => 'Every day at ' . $rule['at'],
        'week' => 'Every '
            . ($days === [1, 2, 3, 4, 5] ? 'weekday' : implode(', ', array_map(static fn ($day) => DAYS[$day], $days)))
            . ' at ' . $rule['at'],
        default => '`' . $workflow['trigger_ref'] . '`',
    };
};
$cell = static fn (string $text): string => str_replace(['|', "\n"], ['\|', ' '], $text);
$text = static fn (string|array $value): string => is_array($value) ? $value['en_US'] : $value;

$count = 0;
foreach (glob($root . '/src/module-workflows-templates/templates/*.json') ?: [] as $path) {
    $envelope = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $template = $envelope['template'];
    $needs = array_diff(
        array_map(static fn ($module) => $packages[$module] ?? $module, $template['requires']['modules'] ?? []),
        // Every shop with a workflow has these
        ['mage-os/workflows', 'mage-os/workflows-actions-core', 'mage-os/workflows-triggers-core']
    );
    sort($needs);
    $topics[$template['category']][$text($template['title'])] = sprintf(
        "| **%s**<br>`%s` | %s | %s | %s | %s |\n",
        $cell($text($template['title'])),
        $template['code'],
        $cell($text($template['description'])),
        $cell($start($envelope['workflow'])),
        $cell(implode('<br>', array_map(static fn ($one) => $text($one['label']), $template['parameters'] ?? [])) ?: '-'),
        implode('<br>', array_map(static fn ($name) => '`' . basename($name) . '`', $needs)) ?: '-'
    );
    $count++;
}

$tables = MARKER . "\n\n" . $count . " templates.\n";
foreach (array_filter($topics) as $topic => $rows) {
    ksort($rows);
    $tables .= "\n## " . $topic . "\n\n| Template | What it does | Starts | Questions | Needs |\n|---|---|---|---|---|\n"
        . implode('', $rows);
}

$old = (string) file_get_contents($file);
$new = rtrim(explode(MARKER, $old)[0]) . "\n\n" . $tables;
if (in_array('--check', $argv, true)) {
    if ($old !== $new) {
        fwrite(STDERR, "CATALOG.md is out of date. Run php dev/tools/template-catalog.php.\n");
        exit(1);
    }
    exit(0);
}
file_put_contents($file, $new);
echo $count . " templates written.\n";
