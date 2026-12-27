<?php

declare(strict_types=1);

namespace McpDevkit\Reload;

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\RequestContext;

/**
 * In-process reload of the MCP server.
 *
 * Re-execs the running server — same PID, same stdio pipe — so edits to tool code
 * are picked up without restarting the MCP client. The replacement process runs
 * the reload boot path (see ReloadBoot): it re-runs discovery, restores the
 * session, answers this pending call, and emits notifications/tools/list_changed
 * so the client refetches its tool list.
 *
 * Call it while stdin is idle, as a deliberate single call. A re-exec discards
 * this process's userland read buffer, so a half-read pipelined request would be
 * lost. Interactive use satisfies that.
 */
final class ReloadTool {
	public function __construct(
		private readonly ?string $entryScript = null,
		private readonly ExecutorInterface $executor = new PcntlExecutor(),
	) {
	}

	/**
	 * Reload the MCP server so code edits take effect without relaunching the client.
	 *
	 * Re-executes the server in place; changed tool code is re-discovered and the
	 * client is told to refresh its tool list. Only returns if the reload could
	 * not be started.
	 */
	public function reload(RequestContext $context): CallToolResult {
		return $this->reloadWith(
			$context->getRequest()->getId(),
			getenv(),
			ReloadBoot::carriedSession($context->getSession()),
		);
	}

	/**
	 * The part worth testing: what the replacement process is handed.
	 *
	 * @param array<string, string> $environment the environment to carry over, normally getenv()
	 * @param array<string, mixed>  $session     what ReloadBoot::carriedSession() kept of the session
	 */
	public function reloadWith(mixed $requestId, array $environment, array $session = []): CallToolResult {
		if (!$this->executor->isAvailable()) {
			return self::error('Reload unavailable: the pcntl extension is not loaded in this PHP build.');
		}

		$script = $this->resolveEntryScript();

		if (null === $script) {
			return self::error('Reload failed: cannot locate the server entry script.');
		}

		// pcntl_exec REPLACES the environment with exactly what it is given, so the
		// current one is carried over wholesale. A hand-built array would silently
		// drop whatever credentials the server was started with.
		$environment[ReloadBoot::ENV_FLAG] = '1';

		// Round-trip the JSON-RPC id with its original type (int vs string) so the
		// reloaded process answers this exact call in a form the client matches.
		$environment[ReloadBoot::ENV_REQUEST_ID] = json_encode($requestId);

		// An object even when empty, so the other side always decodes one. If it
		// can't be encoded the replacement still serves, on a bare session.
		$environment[ReloadBoot::ENV_SESSION] = json_encode((object) $session, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}';

		$this->executor->execute($script, $environment);

		return self::error('Reload failed: could not re-exec '.\PHP_BINARY.'.');
	}

	private function resolveEntryScript(): ?string {
		$candidate = $this->entryScript
			?? (\defined('MCP_ENTRY') ? (string) \constant('MCP_ENTRY') : (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));

		return '' !== $candidate && is_file($candidate) ? $candidate : null;
	}

	private static function error(string $message): CallToolResult {
		return CallToolResult::error([new TextContent($message)]);
	}
}
