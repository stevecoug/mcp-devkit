<?php

declare(strict_types=1);

namespace McpDevkit\Cli;

/**
 * Turns argv into a ParsedArgs. Pure: no I/O, no registry, no schema.
 *
 * The grammar is small on purpose:
 *
 *   server.php                     serve over stdio
 *   server.php --help              usage plus every tool's signature
 *   server.php --list              every tool with its full JSON input schema
 *   server.php <tool> [args...]    run one tool
 *   server.php <tool> --help       usage for one tool
 *
 * Within a tool's arguments, a value must be attached with "=" (--limit=5).
 * A bare --flag is boolean true and --no-flag is boolean false, so no token's
 * meaning depends on the schema of the one before it — argv can be tokenized
 * without knowing anything about the tool.
 */
final class ArgvParser
{
    /**
     * @param list<string> $argv full argv, including the script name at index 0
     *
     * @throws UsageError on an unrecognized global option
     */
    public function parse(array $argv): ParsedArgs
    {
        $tool = null;
        $named = [];
        $positional = [];
        $wantsHelp = false;
        $wantsList = false;
        $endOfFlags = false;

        foreach (\array_slice($argv, 1) as $token) {
            if (!$endOfFlags && '--' === $token) {
                $endOfFlags = true;
                continue;
            }

            if (!$endOfFlags && str_starts_with($token, '--')) {
                $flag = substr($token, 2);

                if ('help' === $flag) {
                    $wantsHelp = true;
                    continue;
                }

                // Before a tool is named, the only options are the devkit's own.
                if (null === $tool) {
                    if ('list' === $flag) {
                        $wantsList = true;
                        continue;
                    }

                    throw new UsageError(\sprintf('Unknown option "--%s".', $flag));
                }

                /** @var array{0: string, 1: string|true} $parts */
                $parts = explode('=', $flag, 2) + [1 => true];
                [$key, $value] = $parts;

                // A flag given more than once collects into a list, for array-typed
                // parameters: --tag=a --tag=b
                $named[$key] = \array_key_exists($key, $named)
                    ? [...(array) $named[$key], $value]
                    : $value;

                continue;
            }

            if (null === $tool) {
                $tool = $token;
                continue;
            }

            $positional[] = $token;
        }

        return new ParsedArgs($tool, $named, $positional, $wantsHelp, $wantsList);
    }
}
