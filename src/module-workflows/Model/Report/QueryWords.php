<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Report;

use MageOS\Workflows\Model\Search\SearchException;

/** A small, bounded vocabulary. A query is data for the report form, never a SQL fragment. */
class QueryWords
{
    /** @var string[] */
    private array $words = [];

    private int $index = 0;

    public static function read(mixed $text): self
    {
        if (!is_string($text) || strlen($text) > 2000 || trim($text) === '') {
            throw new SearchException((string) __('Enter an analytics query of up to 2,000 bytes.'));
        }
        $input = new self();
        $position = 0;
        $token = "/\\G(?:\\s+|[a-zA-Z][a-zA-Z_0-9]*|\\d{4}-\\d\\d-\\d\\d|-[1-9]\\d{0,2}[dwmy]|-?\\d+(?:\\.\\d+)?"
            . "|'[^'\\r\\n\\x00-\\x1F{}]{0,120}'|>=|<=|!=|[=,<>])/";
        while ($position < strlen($text)) {
            if (!preg_match($token, $text, $match, 0, $position)) {
                throw new SearchException((string) __('Check the query near character %1.', $position + 1));
            }
            $word = $match[0];
            $position += strlen($word);
            if (trim($word) !== '') {
                $input->words[] = $word[0] === "'" ? $word : strtolower($word);
            }
        }
        return $input;
    }

    public function take(string $word): bool
    {
        if (($this->words[$this->index] ?? null) !== $word) {
            return false;
        }
        ++$this->index;
        return true;
    }

    public function next(): string
    {
        return $this->words[$this->index++] ?? '';
    }

    public function expect(string $word): void
    {
        if (!$this->take($word)) {
            throw new SearchException((string) __('Expected %1 at word %2 of the query.', strtoupper($word), $this->index + 1));
        }
    }

    public function finish(): void
    {
        if (isset($this->words[$this->index])) {
            throw new SearchException((string) __(
                'Check the clause at word %1. Use FROM, SHOW, WHERE, GROUP BY, dates, ORDER BY and LIMIT in that order.',
                $this->index + 1
            ));
        }
    }
}
