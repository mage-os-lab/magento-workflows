<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * Implemented by actions with settings in which a placeholder is more than a
 * piece of text. A customer called O"Brien must not break a condition or the
 * JSON around the name, and a name in a calculation must stay a text.
 *
 * @api
 */
interface ConfigFieldTypesInterface
{
    /** A serialized condition tree: placeholders are filled in each value of it */
    public const CONDITIONS = 'conditions';

    /** Exact source text or structured data. It must never be treated as a workflow template. */
    public const LITERAL = 'literal';

    /** A calculation: every placeholder becomes a number or a quoted text */
    public const EXPRESSION = 'expression';

    /** JSON: a placeholder stays one value, whatever it contains. Other text is filled as it is. */
    public const JSON = 'json';

    /** HTML: a placeholder is shown as text, only the `table` filter can add HTML. In other texts it writes lines. */
    public const HTML = 'html';

    /** Text in which <...> means something, like a Slack message: a placeholder can't contain such a command */
    public const MARKUP = 'markup';

    /** Instructions for an AI: what a placeholder contains is marked as data, see PromptData */
    public const PROMPT = 'prompt';

    /** One entry per line, or JSON: a placeholder can't start a new entry */
    public const LINES = 'lines';

    /** Empty has a meaning here, like "the workflow's own product". So a placeholder without a value is an error. */
    public const OPTIONAL = 'optional';

    /**
     * Text that people read, like a note or a notification: values appear as they know them, "$708.00" and
     * "Germany" instead of 708.0000 and DE. HTML, MARKUP and PROMPT do the same.
     */
    public const MESSAGE = 'message';

    /**
     * Plain text of an email. The action gets it as HTML: with line breaks, links and tables. Everything else is
     * escaped. Values appear as in MESSAGE.
     */
    public const EMAIL_TEXT = 'email_text';

    /** A web address: in a step that sends a stored key, a placeholder can't decide about the server */
    public const ADDRESS = 'address';

    /**
     * @return array<string, string> setting => one of the types above
     */
    public function getConfigFieldTypes(): array;
}
