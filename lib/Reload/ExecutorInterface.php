<?php

declare(strict_types=1);

namespace McpDevkit\Reload;

/**
 * Replaces the current process image with a fresh run of the entry script.
 *
 * Exists so the interesting part of a reload — deciding what environment the new
 * image starts with — can be asserted on in a test without actually calling
 * pcntl_exec(), which never returns on success and would take the test runner
 * with it.
 */
interface ExecutorInterface
{
    /**
     * Whether this process can be replaced at all.
     */
    public function isAvailable(): bool;

    /**
     * @param string                $script the entry script to re-run
     * @param array<string, string> $env    the complete environment for the new image
     *
     * @return bool never returns on success; false means the exec failed
     */
    public function execute(string $script, array $env): bool;
}
