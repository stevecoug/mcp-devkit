<?php

declare(strict_types=1);

namespace McpDevkit\Reload;

use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Result\InitializeResult;
use Mcp\Schema\ServerCapabilities;
use Mcp\Server\Handler\Request\InitializeHandler;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;

/**
 * Answers `initialize` as the SDK does, but keeps the `listChanged` promise in
 * the capabilities.
 *
 * From mcp/sdk 0.9 the SDK strips `listChanged` from every `initialize` result,
 * on the grounds that handshake-era clients can only receive list changes over
 * `subscriptions/listen`. That holds over HTTP, not over stdio: a stdio server
 * can write `notifications/tools/list_changed` straight down the pipe, which is
 * exactly what reload does. A client honors that notification only if the
 * capability was promised here, so without this reload would silently stop
 * refreshing the tool list.
 *
 * Registered ahead of the SDK's handlers, so it answers instead of them. The SDK
 * handler still does the work (session bookkeeping, version negotiation); only
 * the capabilities in its result are replaced.
 *
 * @implements RequestHandlerInterface<InitializeResult>
 */
final class ListChangedInitializeHandler implements RequestHandlerInterface {
	public function __construct(
		private readonly InitializeHandler $inner,
		private readonly ServerCapabilities $capabilities,
	) {
	}

	public function supports(Request $request): bool {
		return $this->inner->supports($request);
	}

	public function handle(Request $request, SessionInterface $session): Response|Error {
		$response = $this->inner->handle($request, $session);
		$result = $response->result;

		return new Response($response->id, new InitializeResult(
			$this->capabilities,
			$result->serverInfo,
			$result->instructions,
			$result->meta,
			$result->protocolVersion,
		));
	}
}
