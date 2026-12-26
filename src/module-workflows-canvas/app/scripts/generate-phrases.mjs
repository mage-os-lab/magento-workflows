/**
 * Writes ../Model/I18n/PhraseCatalog.php: every t('…') of the app as a normal
 * __() call, so Magento translates the editor like any other page.
 *
 *   npm run phrases
 *
 * canvas.yml runs it and fails when the file changes.
 */
import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import ts from 'typescript';

const app = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const target = resolve(app, '../Model/I18n/PhraseCatalog.php');
const phrases = new Set();

function collect(file) {
  const source = ts.createSourceFile(file, readFileSync(file, 'utf8'), ts.ScriptTarget.Latest, true);
  const visit = (node) => {
    if (ts.isCallExpression(node) && node.expression.getText() === 't' && node.arguments[0]) {
      const [argument] = node.arguments;
      if (ts.isStringLiteralLike(argument)) {
        phrases.add(argument.text);
      }
    }
    ts.forEachChild(node, visit);
  };
  visit(source);
}

for (const entry of readdirSync(join(app, 'src'), { recursive: true, withFileTypes: true })) {
  if (entry.isFile() && /\.tsx?$/.test(entry.name)) {
    collect(join(entry.parentPath, entry.name));
  }
}

const php = (text) => `'${text.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`;
const rows = [...phrases]
  .sort((a, b) => (a < b ? -1 : 1))
  .map((phrase) => `            ${php(phrase)} => (string) __(${php(phrase)}),`);

writeFileSync(
  target,
  `<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\\WorkflowsCanvas\\Model\\I18n;

/**
 * All texts of the editor, translated for the current admin.
 *
 * Generated from the t() calls in app/src. Don't edit, run \`npm run phrases\`.
 */
class PhraseCatalog
{
    /**
     * @return array<string, string> English text => translated text
     */
    public function all(): array
    {
        // phpcs:disable Generic.Files.LineLength
        return [
${rows.join('\n')}
        ];
        // phpcs:enable Generic.Files.LineLength
    }
}
`,
);
console.log(`PhraseCatalog.php: ${rows.length} phrases`);
