<?php

declare(strict_types=1);

namespace McpDevkit\Example;

use Mcp\Capability\Attribute\McpTool;

/**
 * Plain mcp/sdk tool classes — nothing devkit-specific. Their command-line
 * interface comes entirely from these signatures and docblocks.
 */
final class ExampleTools
{
    /**
     * Add two numbers.
     *
     * @param int $a the first addend
     * @param int $b the second addend
     */
    #[McpTool(name: 'add')]
    public function add(int $a, int $b): int
    {
        return $a + $b;
    }

    /**
     * Repeat a message, optionally shouting it.
     *
     * @param string $message the text to repeat
     * @param int    $times   how many times to repeat it
     * @param bool   $shout   uppercase the result
     */
    #[McpTool(name: 'echo_message')]
    public function echoMessage(string $message, int $times = 1, bool $shout = false): string
    {
        $text = implode(' ', array_fill(0, max(1, $times), $message));

        return $shout ? strtoupper($text) : $text;
    }

    /**
     * Summarize a list of tags.
     *
     * @param string[] $tags  the tags to summarize
     * @param bool     $sort  sort them alphabetically
     */
    #[McpTool(name: 'summarize_tags')]
    public function summarizeTags(array $tags, bool $sort = true): array
    {
        if ($sort) {
            sort($tags);
        }

        return ['count' => \count($tags), 'tags' => array_values($tags)];
    }

    /**
     * Fail on purpose, to show how tool errors surface on the command line.
     *
     * @param string $reason why it failed
     */
    #[McpTool(name: 'always_fails')]
    public function alwaysFails(string $reason = 'no reason given'): string
    {
        throw new \RuntimeException('Tool failed: '.$reason);
    }
}
