<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Draft;

use MageOS\Workflows\Model\Text\Parser;
use MageOS\Workflows\Model\Text\TextException;

/**
 * Which values a text uses, for example trigger.increment_id
 */
class TextPaths
{
    private const PATH = '/(?<![\w."\'])(?:trigger|steps|item|loop|workflow|secrets)\.[\w\-]+(?:\.[\w\-]+)*/';

    public function __construct(
        private readonly Parser $parser
    ) {
    }

    /**
     * @return string[]
     */
    public function find(string $text): array
    {
        if (!str_contains($text, '{{') && !str_contains($text, '{%')) {
            return [];
        }
        try {
            return array_values(array_unique($this->walk($this->parser->parse($text), [])));
        } catch (TextException $e) {
            return []; // the validators report it
        }
    }

    /**
     * @param array<int, mixed> $nodes
     * @param string[] $local names that {% for %} gives an entry
     * @return string[]
     */
    private function walk(array $nodes, array $local): array
    {
        $paths = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            switch ($node[0]) {
                case 'output':
                    array_push($paths, ...$this->read($node[1], $local));
                    foreach ($node[2] as $filter) {
                        array_push($paths, ...$this->read(implode(' ', (array) ($filter[1] ?? [])), $local));
                    }
                    break;
                case 'if':
                    foreach ($node[1] as [$condition, $body]) {
                        foreach ($condition ?? [] as $all) {
                            foreach ($all as $comparison) {
                                $compared = $comparison[0] . ' ' . ($comparison[2] ?? '');
                                array_push($paths, ...$this->read($compared, $local));
                            }
                        }
                        array_push($paths, ...$this->walk($body, $local));
                    }
                    break;
                case 'for':
                    array_push(
                        $paths,
                        ...$this->read($node[2], $local),
                        ...$this->walk($node[4], [...$local, $node[1]]),
                        ...$this->walk($node[5], $local)
                    );
                    break;
            }
        }
        return $paths;
    }

    /**
     * @param string[] $local
     * @return string[]
     */
    private function read(string $markup, array $local): array
    {
        preg_match_all(self::PATH, $markup, $matches);

        return array_filter(
            $matches[0],
            static fn (string $path): bool => !in_array(explode('.', $path)[0], $local, true)
        );
    }
}
