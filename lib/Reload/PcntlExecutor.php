<?php

declare(strict_types=1);

namespace McpDevkit\Reload;

/**
 * Re-execs the entry script with pcntl_exec().
 *
 * The process keeps its PID and its file descriptors: 0, 1 and 2 have no
 * CLOEXEC flag, so the stdio pipe to the MCP client survives the exec and the
 * client never notices its server was replaced.
 */
final class PcntlExecutor implements ExecutorInterface
{
    public function isAvailable(): bool
    {
        return \function_exists('pcntl_exec');
    }

    public function execute(string $script, array $env): bool
    {
        // Anything still queued would be lost along with this process image.
        fflush(\STDOUT);

        pcntl_exec(\PHP_BINARY, [$script], $env);

        // Only reached if the exec failed.
        return false;
    }
}
