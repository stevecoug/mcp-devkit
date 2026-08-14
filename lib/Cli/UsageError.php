<?php

declare(strict_types=1);

namespace McpDevkit\Cli;

/**
 * A problem with what the user typed, not with the tool that was asked for.
 *
 * Thrown while tokenizing argv or binding it to a tool's input schema. The CLI
 * turns it into a message plus the tool's usage line and exit code 2, leaving
 * exit code 1 to mean "the tool itself failed".
 */
final class UsageError extends \RuntimeException
{
}
