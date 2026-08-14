<?php

declare(strict_types=1);

namespace McpDevkit\Reload;

/**
 * The other half of a reload: what the replacement process says before it starts
 * serving.
 *
 * The client never re-initialized — from its side the stdio pipe was continuous —
 * so two things are owed to it. First the response to the `reload` call that is
 * still pending, which died with the previous process image. Then a
 * notifications/tools/list_changed, which is what actually makes the client
 * refetch the tool list and see the edited tools.
 *
 * That notification is only honored if `toolsListChanged` was advertised at the
 * *original* initialize, which is why Devkit always sets that capability.
 */
final class ReloadBoot
{
    public const ENV_FLAG = 'MCP_RELOAD';
    public const ENV_REQUEST_ID = 'MCP_RELOAD_REQID';

    public const MESSAGE = 'MCP server reloaded — tools refreshed.';

    /**
     * Whether this process is a reloaded one.
     *
     * @param array<string, string>|null $environment defaults to the real environment
     */
    public static function isReload(?array $environment = null): bool
    {
        $environment ??= getenv();

        return '1' === ($environment[self::ENV_FLAG] ?? null);
    }

    /**
     * The JSON-RPC lines to write, in order, before serving.
     *
     * @param ?string $requestIdJson the pending call's id as JSON, or null if there
     *                               is no call to answer
     *
     * @return list<string> newline-terminated frames
     */
    public static function lines(?string $requestIdJson): array
    {
        $lines = [];

        if (null !== $requestIdJson && '' !== $requestIdJson) {
            $lines[] = self::encode([
                'jsonrpc' => '2.0',
                // Decoded, not passed through, so an id that was a JSON string stays
                // a string and one that was a number stays a number.
                'id' => json_decode($requestIdJson, true),
                'result' => [
                    'content' => [['type' => 'text', 'text' => self::MESSAGE]],
                    'isError' => false,
                ],
            ]);
        }

        $lines[] = self::encode([
            'jsonrpc' => '2.0',
            'method' => 'notifications/tools/list_changed',
        ]);

        return $lines;
    }

    /**
     * @param array<string, mixed> $frame
     */
    private static function encode(array $frame): string
    {
        return json_encode($frame, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n";
    }
}
