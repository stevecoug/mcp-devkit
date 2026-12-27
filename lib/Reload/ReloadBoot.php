<?php

declare(strict_types=1);

namespace McpDevkit\Reload;

use Mcp\Server\Session\SessionInterface;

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
 *
 * The session the client believes in died with the old process too, so what its
 * initialize put there is carried across the exec and restored (see
 * carriedSession() and restoreSession()).
 */
final class ReloadBoot {
	public const ENV_FLAG = 'MCP_RELOAD';
	public const ENV_REQUEST_ID = 'MCP_RELOAD_REQID';
	public const ENV_SESSION = 'MCP_RELOAD_SESSION';

	public const MESSAGE = 'MCP server reloaded — tools refreshed.';

	/**
	 * The SDK's session keys that describe the connection rather than one request:
	 * what initialize negotiated, the client's chosen log level, and who opened the
	 * session. Anything else in a session belongs to requests in flight, which the
	 * exec ends anyway.
	 *
	 * `_mcp.principal` is the one the SDK refuses to serve a session without: a
	 * session that doesn't record who opened it "serves no one". Over stdio it is
	 * always null — no transport-level authentication — but it must be present.
	 */
	public const CARRIED_SESSION_KEYS = [
		'client_info',
		'client_capabilities',
		'protocol_version',
		'initialized',
		'_mcp.logging_level',
		'_mcp.principal',
	];

	private const PRINCIPAL_KEY = '_mcp.principal';

	/**
	 * Whether this process is a reloaded one.
	 *
	 * @param array<string, string>|null $environment defaults to the real environment
	 */
	public static function isReload(?array $environment = null): bool {
		$environment ??= getenv();

		return '1' === ($environment[self::ENV_FLAG] ?? null);
	}

	/**
	 * The parts of the old session the replacement process needs, for the
	 * environment it is exec'd with.
	 *
	 * @return array<string, mixed> only the keys the session actually holds
	 */
	public static function carriedSession(SessionInterface $session): array {
		$carried = [];

		foreach (self::CARRIED_SESSION_KEYS as $key) {
			if ($session->has($key)) {
				$carried[$key] = $session->get($key);
			}
		}

		return $carried;
	}

	/**
	 * Puts the carried keys into the replacement process's session.
	 *
	 * The principal is set even when nothing was carried (no variable, or JSON that
	 * doesn't decode to an object): stdio's principal is always null, and without
	 * the key the SDK refuses every request the client sends next.
	 *
	 * @param ?string $carriedJson the ENV_SESSION value, or null if it was not set
	 */
	public static function restoreSession(SessionInterface $session, ?string $carriedJson): void {
		$carried = null === $carriedJson ? null : json_decode($carriedJson, true);

		if (\is_array($carried)) {
			foreach (self::CARRIED_SESSION_KEYS as $key) {
				if (\array_key_exists($key, $carried)) {
					$session->set($key, $carried[$key]);
				}
			}
		}

		if (!$session->has(self::PRINCIPAL_KEY)) {
			$session->set(self::PRINCIPAL_KEY, null);
		}
	}

	/**
	 * The JSON-RPC lines to write, in order, before serving.
	 *
	 * @param ?string $requestIdJson the pending call's id as JSON, or null if there
	 *                               is no call to answer
	 *
	 * @return list<string> newline-terminated frames
	 */
	public static function lines(?string $requestIdJson): array {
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
	private static function encode(array $frame): string {
		return json_encode($frame, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n";
	}
}
