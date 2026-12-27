<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

/**
 * i18n phrase collector for the workflows monorepo.
 *
 * Stands in for `bin/magento i18n:collect-phrases`, which needs an installed
 * Magento to run. It walks each src/module-* package and writes that package's
 * own translatable phrases to <package>/i18n/en_US.csv as identity rows
 * ("Source","Source") — en_US is the source locale, so nothing is translated
 * here; the catalog only exists so translators of other locales have a complete
 * phrase list and so `__()` calls resolve against a real dictionary entry.
 *
 * What counts as a phrase (mirroring Magento's parser adapters):
 *
 *   - PHP / PHTML: the first argument of `__(...)` and `->__(...)` when it is a
 *     single literal string. Collected with token_get_all, so occurrences in
 *     comments and inside other string literals are not seen. A first argument
 *     that is a variable, a concatenation, or a constant is skipped — Magento
 *     cannot extract those either, and guessing would put phantom rows in the
 *     catalog. `new Phrase('literal')` counts as well.
 *   - PHP lists of labels, which are translated later on by `__($label)`: the
 *     value of an array key 'label' or 'help', and the values of constant maps
 *     (code => text) in a file that contains such a call.
 *   - JS (and inline JS in .phtml): `$t('...')` and `$.mage.__('...')` with a
 *     literal argument.
 *   - TS / TSX under src/module-workflows-canvas/app/src/: `t('...')` with a
 *     literal argument — the canvas React app's translation helper.
 *   - XML: any element carrying a `translate` attribute. `translate="true"`
 *     translates the element's own text; `translate="label comment"` translates
 *     the named attributes, or — as system.xml does — the named child elements.
 *   - HTML: `{{trans "..."}}` in emails, and `i18n: '...'` and
 *     `translate="'...'"` in the templates of the admin's JavaScript.
 *   - Workflow templates (JSON): title, description, category, the label and note
 *     of the settings, and the names and texts in the workflow (see TemplateTexts).
 *   - menu.xml / acl.xml: the `title` attribute of `<add>` and `<resource>`.
 *     Magento translates those at render time without a `translate` marker.
 *
 * Deliberately out of scope:
 *
 *   - Test/ directories (fixtures are not shipped UI copy).
 *   - Everything under src/module-workflows-canvas/app/ except app/src/ — the
 *     app's dependencies, build output, unit tests and e2e specs are not
 *     shipped UI copy. English still hardcoded in TSX outside a `t()` call is
 *     invisible to the scan by design: only call sites become catalog rows.
 *
 * A row the scan doesn't find stays as long as its text still occurs somewhere in
 * the package, so a phrase from a source this scanner does not understand can be
 * added by hand. Rows whose text is gone from the code are dropped.
 *
 * Usage:
 *   php dev/tools/i18n-collect-phrases.php            # rewrite catalogs
 *   php dev/tools/i18n-collect-phrases.php --check    # exit 1 if out of date
 *   php dev/tools/i18n-collect-phrases.php --print    # report, write nothing
 */

namespace MageOS\Workflows\Dev\I18n;

const SRC_DIR = __DIR__ . '/../../src';

/** Directory names never scanned, at any depth. */
const SKIP_DIRS = ['Test', 'node_modules', 'vendor', 'dist', 'app'];

/**
 * Package-relative directory scanned back in despite `app` being in SKIP_DIRS:
 * the canvas React app's own sources, without its node_modules/, dist/, test/
 * or e2e/ siblings.
 */
const APP_SRC_DIR = 'app/src';

/**
 * Packages that intentionally ship no catalog even though the scan may find
 * nothing — keyed by package dir name, value is the reason (printed in reports).
 */
const NO_CATALOG_REASON = [
    'metapackage-workflows-suite' => 'metapackage, no code',
];

/* -------------------------------------------------------------------------- */
/* PHP / PHTML                                                                */
/* -------------------------------------------------------------------------- */

/**
 * Phrases from `__('literal')` / `->__('literal')` call sites.
 *
 * @return string[]
 */
function parsePhp(string $code): array
{
    $phrases = [];
    $tokens = @token_get_all($code);
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token)) {
            continue;
        }
        $before = previousMeaningful($tokens, $i);
        $isAfter = static fn (int $type): bool => is_array($before) && $before[0] === $type;
        // `function __(...)` is a declaration, not a call.
        $isCall = $token[0] === T_STRING && $token[1] === '__' && !$isAfter(T_FUNCTION);
        if (!$isCall && !($isAfter(T_NEW) && preg_match('/(^|\\\\)Phrase$/', $token[1]))) {
            continue;
        }

        $j = nextMeaningfulIndex($tokens, $i);
        if ($j === null || $tokens[$j] !== '(') {
            continue;
        }

        $phrase = readLiteralArgument($tokens, $j);
        if ($phrase !== null && $phrase !== '') {
            $phrases[] = $phrase;
        }
    }

    return array_merge($phrases, parseLabelLists($code, $tokens));
}

/**
 * Texts in arrays that are translated somewhere else with `__($label)` or `new Phrase(self::LABELS[$code])`
 *
 * @param array<int, array{0:int,1:string,2:int}|string> $tokens
 * @return string[]
 */
function parseLabelLists(string $code, array $tokens): array
{
    $phrases = [];
    $translatesVariables = preg_match('/\b(?:__|new Phrase)\(\s*(?:\$|self::)/', $code) === 1;
    $isConstant = false;
    foreach ($tokens as $i => $token) {
        if (is_array($token) && $token[0] === T_CONST) {
            $isConstant = true;
        } elseif ($token === ';') {
            $isConstant = false;
        }
        if (!is_array($token) || $token[0] !== T_DOUBLE_ARROW) {
            continue;
        }
        $key = previousMeaningful($tokens, $i);
        $isLabel = is_array($key) && in_array($key[1], ["'label'", '"label"', "'help'"], true);
        $value = nextMeaningfulIndex($tokens, $i);
        if (($isLabel || ($isConstant && $translatesVariables))
            && $value !== null && is_array($tokens[$value]) && $tokens[$value][0] === T_CONSTANT_ENCAPSED_STRING
        ) {
            $phrases[] = (string) decodePhpLiteral($tokens[$value][1]);
        }
    }

    // Constants also map codes to codes
    return array_filter($phrases, static fn (string $phrase): bool => preg_match('/^\p{Lu}/u', $phrase) === 1);
}

/**
 * Emails and Knockout templates
 *
 * @return string[]
 */
function parseHtml(string $code): array
{
    $literal = '(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")';

    return matchCallLiterals($code, [
        '/\{\{trans\s+' . $literal . '/',
        '/\bi18n:\s*' . $literal . '/',
        '/\b(?:translate|args)="(\'(?:[^\'\\\\]|\\\\.)*\')"/',
    ]);
}

/**
 * What the template gallery shows of a workflow template, and the texts in its workflow
 *
 * @return string[]
 */
function parseTemplateJson(string $code): array
{
    $file = json_decode($code, true);
    $template = $file['template'] ?? null;
    if (!is_array($template)) {
        return [];
    }
    $texts = [$template['title'] ?? '', $template['description'] ?? '', $template['category'] ?? ''];
    foreach ($template['parameters'] ?? [] as $parameter) {
        array_push($texts, $parameter['label'] ?? '', $parameter['note'] ?? '');
        array_push($texts, ...array_column($parameter['options'] ?? [], 'label'));
    }
    foreach (['Definition/Definition', 'Template/TemplateTexts'] as $class) {
        require_once SRC_DIR . '/module-workflows/Model/' . $class . '.php';
    }
    array_push($texts, ...\MageOS\Workflows\Model\Template\TemplateTexts::collect((array) ($file['workflow'] ?? [])));

    // Either one text, or one for each language
    $texts = array_map(static fn (mixed $text): mixed => is_array($text) ? $text['en_US'] ?? '' : $text, $texts);

    return array_filter($texts, static fn (mixed $text): bool => is_string($text) && $text !== '');
}

/**
 * Read the first argument of a call whose `(` sits at $openIndex, when that
 * argument is one literal string or a concatenation of literal strings.
 *
 * `__('long sentence ' . 'split over lines')` is one phrase — the sources here
 * wrap long messages that way, and Magento's own parser joins them too. Any
 * non-literal operand (variable, constant, function call) makes the argument
 * dynamic, and the call site is skipped rather than guessed at.
 *
 * @param array<int, array{0:int,1:string,2:int}|string> $tokens
 */
function readLiteralArgument(array $tokens, int $openIndex): ?string
{
    $phrase = '';
    $index = nextMeaningfulIndex($tokens, $openIndex);

    while (true) {
        if ($index === null) {
            return null;
        }
        $token = $tokens[$index];
        if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }
        $part = decodePhpLiteral($token[1]);
        if ($part === null) {
            return null;
        }
        $phrase .= $part;

        $index = nextMeaningfulIndex($tokens, $index);
        if ($index === null) {
            return null;
        }
        if ($tokens[$index] === ',' || $tokens[$index] === ')') {
            return $phrase;
        }
        if ($tokens[$index] !== '.') {
            // Some other operator: the argument is an expression, not a phrase.
            return null;
        }
        $index = nextMeaningfulIndex($tokens, $index);
    }
}

/**
 * @param array<int, array{0:int,1:string,2:int}|string> $tokens
 * @return array{0:int,1:string,2:int}|string|null
 */
function previousMeaningful(array $tokens, int $from)
{
    for ($i = $from - 1; $i >= 0; $i--) {
        if (isSkippableToken($tokens[$i])) {
            continue;
        }
        return $tokens[$i];
    }
    return null;
}

/**
 * @param array<int, array{0:int,1:string,2:int}|string> $tokens
 */
function nextMeaningfulIndex(array $tokens, int $from): ?int
{
    $count = count($tokens);
    for ($i = $from + 1; $i < $count; $i++) {
        if (isSkippableToken($tokens[$i])) {
            continue;
        }
        return $i;
    }
    return null;
}

/**
 * @param array{0:int,1:string,2:int}|string $token
 */
function isSkippableToken($token): bool
{
    return is_array($token)
        && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
}

/**
 * Turn a PHP string literal (quotes included) into its runtime value.
 *
 * Double-quoted literals containing interpolation are rejected (null) — the
 * phrase would depend on runtime state, so it is not a catalog row.
 */
function decodePhpLiteral(string $literal): ?string
{
    $quote = $literal[0] ?? '';
    $body = substr($literal, 1, -1);

    if ($quote === "'") {
        return strtr($body, ['\\\\' => '\\', "\\'" => "'"]);
    }

    if ($quote !== '"') {
        return null;
    }

    // `$var`, `{$expr}` and `${expr}` mean interpolation; escaped `\$` does not.
    if (preg_match('/(?<!\\\\)(?:\$\{?[A-Za-z_\x80-\xff]|\{\$)/', $body)) {
        return null;
    }

    $out = '';
    $len = strlen($body);
    for ($i = 0; $i < $len; $i++) {
        if ($body[$i] !== '\\' || $i + 1 >= $len) {
            $out .= $body[$i];
            continue;
        }
        $next = $body[++$i];
        switch ($next) {
            case 'n':
                $out .= "\n";
                break;
            case 't':
                $out .= "\t";
                break;
            case 'r':
                $out .= "\r";
                break;
            case 'v':
                $out .= "\v";
                break;
            case 'f':
                $out .= "\f";
                break;
            case 'e':
                $out .= "\033";
                break;
            case '\\':
            case '"':
            case '$':
                $out .= $next;
                break;
            default:
                // \x41, \101, \u{1F600} and anything unrecognised: keep verbatim
                // rather than half-decode. None occur in this codebase; if one
                // appears, the row is visibly wrong instead of silently wrong.
                $out .= '\\' . $next;
        }
    }

    return $out;
}

/* -------------------------------------------------------------------------- */
/* JavaScript (standalone .js, inline <script> in .phtml, canvas TS/TSX)       */
/* -------------------------------------------------------------------------- */

/**
 * Phrases from `$t('literal')` and `$.mage.__('literal')`.
 *
 * @return string[]
 */
function parseJs(string $code): array
{
    return matchCallLiterals($code, [
        '/(?<![\w$.])\$t\(\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")\s*[),]/',
        '/\$\.mage\.__\(\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")\s*[),]/',
    ]);
}

/**
 * Phrases from `t('literal')`, the canvas app's translation helper.
 *
 * The lookbehind keeps the match to a bare `t` — `$t(`, `format(`, `import(`
 * and `?.split(` all end in a word character, `$` or `.` and are skipped.
 *
 * @return string[]
 */
function parseTs(string $code): array
{
    return matchCallLiterals($code, [
        '/(?<![\w$.])t\(\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")\s*[),]/',
    ]);
}

/**
 * First arguments of the calls matched by $patterns, whose capture group 1 is a
 * quoted literal. Template literals and concatenations do not match, so — as on
 * the PHP side — a dynamic argument is skipped rather than guessed at.
 *
 * @param string[] $patterns
 * @return string[]
 */
function matchCallLiterals(string $code, array $patterns): array
{
    $phrases = [];

    foreach ($patterns as $pattern) {
        if (!preg_match_all($pattern, $code, $matches)) {
            continue;
        }
        foreach ($matches[1] as $literal) {
            $phrase = decodeJsLiteral($literal);
            if ($phrase !== '') {
                $phrases[] = $phrase;
            }
        }
    }

    return $phrases;
}

function decodeJsLiteral(string $literal): string
{
    $body = substr($literal, 1, -1);

    return preg_replace_callback(
        '/\\\\(.)/',
        static function (array $m): string {
            return match ($m[1]) {
                'n' => "\n",
                't' => "\t",
                'r' => "\r",
                default => $m[1],
            };
        },
        $body
    ) ?? $body;
}

/* -------------------------------------------------------------------------- */
/* XML                                                                        */
/* -------------------------------------------------------------------------- */

/**
 * @return string[]
 */
function parseXml(string $path): array
{
    $phrases = [];

    $previous = libxml_use_internal_errors(true);
    $doc = new \DOMDocument();
    $loaded = $doc->load($path, LIBXML_NOCDATA | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    if (!$loaded) {
        fwrite(STDERR, "warning: could not parse XML {$path}\n");
        return [];
    }

    $xpath = new \DOMXPath($doc);

    /** @var \DOMElement $element */
    foreach ($xpath->query('//*[@translate]') ?: [] as $element) {
        $translate = trim($element->getAttribute('translate'));
        foreach (preg_split('/[\s,]+/', $translate) ?: [] as $target) {
            if ($target === '') {
                continue;
            }
            if ($target === 'true') {
                $phrases[] = normalise($element->textContent);
                continue;
            }
            if ($element->hasAttribute($target)) {
                $phrases[] = normalise($element->getAttribute($target));
                continue;
            }
            // system.xml style: translate="label comment" naming child elements.
            foreach ($element->childNodes as $child) {
                if ($child instanceof \DOMElement && $child->localName === $target) {
                    $phrases[] = normalise($child->textContent);
                }
            }
        }
    }

    // Attributes Magento (or this suite) translates at render time without a
    // `translate` marker, keyed by file name so the xpath stays narrow.
    $untagged = [
        // <add title="..."/> in the admin menu, <resource title="..."/> in ACL.
        'menu.xml' => '//add[@title]/@title',
        'acl.xml' => '//resource[@title]/@title',
        // workflow_triggers.xsd documents label and group as translatable UI copy.
        'workflow_triggers.xml' => '//trigger/@label | //trigger/@group',
        // Shown in the admin "Load default template" picker.
        'email_templates.xml' => '//template/@label',
    ];

    $query = $untagged[basename($path)] ?? null;
    if ($query !== null) {
        foreach ($xpath->query($query) ?: [] as $attribute) {
            $phrases[] = normalise($attribute->nodeValue ?? '');
        }
    }

    return array_values(array_filter($phrases, static fn(string $p): bool => $p !== ''));
}

/**
 * Collapse the incidental whitespace that XML indentation introduces into
 * multi-line element text, which is how Magento renders it anyway.
 */
function normalise(string $text): string
{
    return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
}

/* -------------------------------------------------------------------------- */
/* Walking                                                                    */
/* -------------------------------------------------------------------------- */

/**
 * @return string[] absolute file paths
 */
function collectFiles(string $dir): array
{
    $files = [];
    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            static function (\SplFileInfo $current): bool {
                return !$current->isDir() || !in_array($current->getFilename(), SKIP_DIRS, true);
            }
        )
    );

    /** @var \SplFileInfo $file */
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $files[] = $file->getPathname();
        }
    }

    sort($files);
    return $files;
}

/**
 * @return string[] phrases, de-duplicated, in case-insensitive alphabetical order
 */
function collectPackagePhrases(string $packageDir): array
{
    $phrases = [];

    foreach (collectFiles($packageDir) as $file) {
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (!in_array($extension, ['php', 'phtml', 'js', 'xml', 'html', 'json'], true)) {
            continue;
        }

        if ($extension === 'xml') {
            $phrases = array_merge($phrases, parseXml($file));
            continue;
        }

        $code = (string) file_get_contents($file);

        if ($extension === 'html') {
            $phrases = array_merge($phrases, parseHtml($code));
        }
        if ($extension === 'json' && basename(dirname($file)) === 'templates') {
            $phrases = array_merge($phrases, parseTemplateJson($code));
        }

        if ($extension === 'php' || $extension === 'phtml') {
            $phrases = array_merge($phrases, parsePhp($code));
        }
        if ($extension === 'js' || $extension === 'phtml') {
            // .phtml is scanned twice on purpose: `__()` in the PHP islands and
            // `$.mage.__()` in the inline <script> block are both real call sites.
            $phrases = array_merge($phrases, parseJs($code));
        }
    }

    $appSrc = $packageDir . '/' . APP_SRC_DIR;
    if (is_dir($appSrc)) {
        foreach (collectFiles($appSrc) as $file) {
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (!in_array($extension, ['ts', 'tsx'], true)) {
                continue;
            }
            $phrases = array_merge($phrases, parseTs((string) file_get_contents($file)));
        }
    }

    return $phrases;
}

/**
 * Whether a text is still written somewhere in the code, as a whole
 */
function occurs(string $phrase, string $code): bool
{
    foreach (["'%s'", '"%s"', '>%s<'] as $format) {
        if (str_contains($code, sprintf($format, $phrase))) {
            return true;
        }
    }

    return false;
}

/**
 * Everything written in the package
 */
function readPackage(string $packageDir): string
{
    $code = '';
    foreach ([...collectFiles($packageDir), ...glob($packageDir . '/' . APP_SRC_DIR . '/*.ts*') ?: []] as $file) {
        if (preg_match('/\.(php|phtml|js|xml|html|json|tsx?)$/', $file)) {
            $code .= file_get_contents($file);
        }
    }

    return strtr($code, ["\\'" => "'", '\\"' => '"', '&quot;' => '"', '&amp;' => '&']);
}

/* -------------------------------------------------------------------------- */
/* CSV                                                                        */
/* -------------------------------------------------------------------------- */

/**
 * @return string[] the source column of an existing catalog
 */
function readCatalog(string $path): array
{
    if (!is_file($path)) {
        return [];
    }

    $rows = [];
    $handle = fopen($path, 'r');
    if ($handle === false) {
        return [];
    }
    while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
        if ($row === [null] || $row === false || !isset($row[0]) || $row[0] === '') {
            continue;
        }
        $rows[] = $row[0];
    }
    fclose($handle);

    return $rows;
}

/**
 * @param string[] $phrases
 */
function renderCatalog(array $phrases): string
{
    $out = '';
    foreach ($phrases as $phrase) {
        $escaped = str_replace('"', '""', $phrase);
        $out .= '"' . $escaped . '","' . $escaped . '"' . "\n";
    }
    return $out;
}

/**
 * @param string[] $phrases
 * @return string[]
 */
function sortPhrases(array $phrases): array
{
    $unique = array_values(array_unique($phrases));
    usort($unique, static function (string $a, string $b): int {
        return strcasecmp($a, $b) ?: strcmp($a, $b);
    });
    return $unique;
}

/* -------------------------------------------------------------------------- */
/* Main                                                                       */
/* -------------------------------------------------------------------------- */

$options = array_slice($argv, 1);
$check = in_array('--check', $options, true);
$printOnly = in_array('--print', $options, true);

$srcDir = realpath(SRC_DIR);
if ($srcDir === false) {
    fwrite(STDERR, "error: src/ not found\n");
    exit(1);
}

$packages = glob($srcDir . '/*', GLOB_ONLYDIR) ?: [];
sort($packages);

$stale = [];
$totals = [];

foreach ($packages as $packageDir) {
    $name = basename($packageDir);
    $catalogPath = $packageDir . '/i18n/en_US.csv';

    if (isset(NO_CATALOG_REASON[$name])) {
        continue;
    }

    $found = collectPackagePhrases($packageDir);
    $existing = readCatalog($catalogPath);
    $onlyInCatalog = array_values(array_diff($existing, $found));
    $code = $onlyInCatalog === [] ? '' : readPackage($packageDir);
    $kept = array_filter($onlyInCatalog, static fn (string $phrase): bool => occurs($phrase, $code));
    $phrases = sortPhrases(array_merge($kept, $found));

    if ($phrases === []) {
        $totals[$name] = 0;
        continue;
    }

    $totals[$name] = count($phrases);
    $newRows = array_values(array_diff($phrases, $existing));

    $contents = renderCatalog($phrases);
    $current = is_file($catalogPath) ? (string) file_get_contents($catalogPath) : null;

    printf(
        "%-40s %4d phrases (%d missing, %d no longer used)\n",
        $name,
        count($phrases),
        count($newRows),
        count($onlyInCatalog) - count($kept)
    );
    foreach ($newRows as $phrase) {
        printf("    missing: %s\n", $phrase);
    }
    foreach (array_diff($onlyInCatalog, $kept) as $phrase) {
        printf("    no longer used: %s\n", $phrase);
    }
    foreach ($kept as $phrase) {
        printf("    kept (not found by scan): %s\n", $phrase);
    }

    if ($printOnly) {
        continue;
    }

    if ($current === $contents) {
        continue;
    }

    if ($check) {
        $stale[] = $name;
        continue;
    }

    if (!is_dir(dirname($catalogPath))) {
        mkdir(dirname($catalogPath), 0755, true);
    }
    file_put_contents($catalogPath, $contents);
}

printf("\n%d phrases across %d packages\n", array_sum($totals), count(array_filter($totals)));

if ($check && $stale !== []) {
    fwrite(STDERR, "\nout-of-date catalogs: " . implode(', ', $stale) . "\n");
    fwrite(STDERR, "run: php dev/tools/i18n-collect-phrases.php\n");
    exit(1);
}

exit(0);
