<?php

declare(strict_types=1);

namespace McpDevkit\Cli;

/**
 * The result of tokenizing argv: which tool was named and the raw, uncoerced
 * arguments for it.
 *
 * Deliberately schema-free. Turning these strings into typed tool arguments is
 * ArgumentBinder's job, which keeps parsing testable without a registry and
 * keeps the two failure modes ("you typed nonsense" vs "that value is wrong for
 * this parameter") in separate places.
 */
final class ParsedArgs
{
    /**
     * @param ?string                                 $tool       the tool named on the command line, if any
     * @param array<string, string|bool|list<string>> $named      --name=value values keyed exactly as written; a bare
     *                                                            --flag is true, a repeated flag becomes a list
     * @param list<string>                            $positional positional values, in the order given
     */
    public function __construct(
        public readonly ?string $tool = null,
        public readonly array $named = [],
        public readonly array $positional = [],
        public readonly bool $wantsHelp = false,
        public readonly bool $wantsList = false,
    ) {
    }

    /**
     * True when nothing was asked of the CLI, i.e. the server should serve.
     */
    public function isServeMode(): bool
    {
        return null === $this->tool && !$this->wantsHelp && !$this->wantsList;
    }
}
