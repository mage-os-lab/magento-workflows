<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

/**
 * Tries every template of the gallery in a real shop: installs it, switches
 * it on, creates records that match and others that don't, and looks at what
 * really happened. See README.md.
 *
 * php dev/tests/shop/templates.php --shop=<disposable shop folder> [template code ...]
 */

use MageOS\Workflows\Model\Template\CompatibilityChecker;
use MageOS\Workflows\Model\Template\CompatibilityReason;
use MageOS\Workflows\Model\Template\TemplateSourceInterface;

$folder = '';
$only = [];
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--shop=')) {
        $folder = substr($argument, 7);
    } else {
        $only[] = $argument;
    }
}
if ($folder === '' || !is_file($folder . '/app/bootstrap.php')) {
    throw new InvalidArgumentException('Use --shop=<disposable shop folder>. This creates orders and changes records.');
}
require $folder . '/app/bootstrap.php';
require __DIR__ . '/Shop.php';

$scenarios = [];
foreach (glob(__DIR__ . '/templates/*.php') ?: [] as $file) {
    $cases = require $file;
    $duplicates = array_intersect_key($scenarios, $cases);
    if ($duplicates) {
        throw new LogicException('Duplicate template scenarios for ' . implode(', ', array_keys($duplicates)));
    }
    $scenarios += $cases;
}

// Consumers can end the whole process, for example after a change of the configuration
$isDone = false;
register_shutdown_function(static function () use (&$isDone): void {
    if (!$isDone) {
        echo "Stopped in the middle.\n";
        exit(1);
    }
});

$shop = new Shop(array_merge(...array_values(array_column($scenarios, 'doubles'))));
$checker = $shop->om->get(CompatibilityChecker::class);
$failed = 0;
$skipped = 0;
$count = 0;
foreach ($shop->om->get(TemplateSourceInterface::class)->list() as $template) {
    $code = $template->getCode();
    if ($only !== [] && !in_array($code, $only, true)) {
        continue;
    }
    $compatibility = $checker->check($template);
    if ($compatibility->hasReasonWithCode(CompatibilityReason::MISSING_MODULE)) {
        $skipped++;
        printf("  skip  %s: %s\n", $code, implode(' ', $compatibility->getMessages()));
        continue;
    }
    $count++;
    $started = microtime(true);
    try {
        $shop->assert($compatibility->isCompatible(), implode(' ', $compatibility->getMessages()));
        $scenario = $scenarios[$code] ?? null;
        $shop->assert($scenario !== null, 'Nobody has written down what it should do. Add it to dev/tests/shop/templates.');
        $answers = $scenario['answers'] ?? [];
        $shop->install($code, $template->getParameters(), $answers instanceof Closure ? $answers($shop) : $answers);
        $scenario['try']($shop);
        printf("  ok    %s (%.1f s)\n", $code, microtime(true) - $started);
    } catch (Throwable $e) {
        $failed++;
        $where = $e instanceof Broken ? '' : sprintf(' (%s, %s:%d)', get_class($e), basename($e->getFile()), $e->getLine());
        printf("  FAIL  %s: %s%s\n", $code, $e->getMessage(), $where);
        if (getenv("TRACE")) {
            echo $e->getTraceAsString(), "\n";
        }
    } finally {
        $shop->remove();
    }
}
printf("%d templates, %d failed, %d skipped\n", $count, $failed, $skipped);
$isDone = true;
exit($failed > 0 || $count === 0 ? 1 : 0);
