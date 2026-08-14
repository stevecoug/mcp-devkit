<?php

declare(strict_types=1);

namespace McpDevkit\Cli;

use Mcp\Schema\Tool;

/**
 * Renders help text from tool input schemas. Pure: schemas in, strings out.
 */
final class UsageFormatter
{
    public function __construct(
        private readonly string $script = 'server.php',
    ) {
    }

    /**
     * The argument part of a usage line: `<project> [status=unresolved] [limit=20]`.
     */
    public function signature(Tool $tool): string
    {
        $parts = [];
        $required = ArgumentBinder::required($tool->inputSchema);

        foreach (ArgumentBinder::properties($tool->inputSchema) as $name => $schema) {
            if (\in_array($name, $required, true)) {
                $parts[] = '<'.$name.'>';
            } elseif (\array_key_exists('default', $schema)) {
                $parts[] = '['.$name.'='.self::literal($schema['default']).']';
            } else {
                $parts[] = '['.$name.']';
            }
        }

        return implode(' ', $parts);
    }

    /**
     * The one-line `Usage: …` header for a single tool.
     */
    public function usage(Tool $tool): string
    {
        return rtrim(\sprintf('Usage: %s %s %s', $this->script, $tool->name, $this->signature($tool)));
    }

    /**
     * Full help for one tool: usage, description, then a table of its arguments.
     */
    public function toolHelp(Tool $tool): string
    {
        $out = $this->usage($tool)."\n";

        if (null !== $tool->description && '' !== trim($tool->description)) {
            $out .= "\n".trim($tool->description)."\n";
        }

        $properties = ArgumentBinder::properties($tool->inputSchema);

        if ([] === $properties) {
            return $out."\nThis tool takes no arguments.\n";
        }

        $required = ArgumentBinder::required($tool->inputSchema);
        $rows = [];

        foreach ($properties as $name => $schema) {
            $type = $schema['type'] ?? 'mixed';
            $type = \is_array($type) ? implode('|', $type) : (string) $type;

            if (isset($schema['enum']) && \is_array($schema['enum'])) {
                $type = implode('|', array_map(self::literal(...), $schema['enum']));
            }

            $rows[] = [
                $name,
                $type,
                \in_array($name, $required, true) ? '(required)' : (
                    \array_key_exists('default', $schema) ? '= '.self::literal($schema['default']) : '(optional)'
                ),
                trim((string) ($schema['description'] ?? '')),
            ];
        }

        return $out."\n".self::table($rows);
    }

    /**
     * Usage plus a one-line summary of every tool.
     *
     * @param list<Tool> $tools
     */
    public function globalHelp(array $tools): string
    {
        $out = \sprintf("Usage: %s <tool> [args...]\n", $this->script);

        if ([] === $tools) {
            $out .= "\nNo tools are registered.\n";
        } else {
            $out .= "\n";

            foreach ($tools as $tool) {
                $out .= '  '.rtrim($tool->name.' '.$this->signature($tool))."\n";

                $summary = self::firstLine($tool->description);
                if ('' !== $summary) {
                    $out .= '      '.$summary."\n";
                }
            }
        }

        return $out."\n".self::table([
            [$this->script.' --list', 'every tool with its full JSON input schema'],
            [$this->script.' <tool> --help', 'detailed usage for one tool'],
        ]);
    }

    /**
     * Every tool with its raw input schema, for when the rendered help isn't enough.
     *
     * @param list<Tool> $tools
     */
    public function listing(array $tools): string
    {
        $out = '';

        foreach ($tools as $tool) {
            $out .= $tool->name."\n";

            $summary = self::firstLine($tool->description);
            if ('' !== $summary) {
                $out .= '  '.$summary."\n";
            }

            $json = json_encode($tool->inputSchema, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES);
            $out .= '  '.str_replace("\n", "\n  ", false === $json ? '{}' : $json)."\n\n";
        }

        return $out;
    }

    /**
     * Renders a value the way it would be typed on the command line.
     */
    private static function literal(mixed $value): string
    {
        return match (true) {
            true === $value => 'true',
            false === $value => 'false',
            null === $value => 'null',
            \is_scalar($value) => (string) $value,
            default => json_encode($value, \JSON_UNESCAPED_SLASHES) ?: '?',
        };
    }

    private static function firstLine(?string $text): string
    {
        return trim(strtok(trim((string) $text), "\n") ?: '');
    }

    /**
     * Left-aligns columns, padding all but the last.
     *
     * @param list<list<string>> $rows
     */
    private static function table(array $rows): string
    {
        $widths = [];

        foreach ($rows as $row) {
            foreach ($row as $column => $cell) {
                $widths[$column] = max($widths[$column] ?? 0, mb_strlen($cell));
            }
        }

        $out = '';

        foreach ($rows as $row) {
            $line = '';

            foreach ($row as $column => $cell) {
                $line .= $column === array_key_last($row)
                    ? $cell
                    : $cell.str_repeat(' ', $widths[$column] - mb_strlen($cell) + 2);
            }

            $out .= '  '.rtrim($line)."\n";
        }

        return $out;
    }
}
