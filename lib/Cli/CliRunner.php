<?php

declare(strict_types=1);

namespace McpDevkit\Cli;

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Result\InputRequiredResult;
use Mcp\Schema\Tool;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Exception\RegistryException;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\Exception\ToolNotFoundException;
use Mcp\Server\RequestContext;
use Mcp\Server\Session\SessionManagerInterface;

/**
 * Runs one tool from the command line, or prints help.
 *
 * The invocation path mirrors the SDK's CallToolHandler — same registry lookup,
 * same schema validation, same ReferenceHandler, same result formatting — so what
 * the shell shows is what an MCP client would have received.
 */
final class CliRunner {
	private readonly SchemaValidator $schemaValidator;

	/**
	 * @param list<string> $hiddenTools tools that exist for clients but can't be run from a
	 *                                  shell (reload, which re-execs into serve mode)
	 * @param resource     $stdout
	 * @param resource     $stderr
	 */
	public function __construct(
		private readonly RegistryInterface $registry,
		private readonly ReferenceHandlerInterface $referenceHandler,
		private readonly SessionManagerInterface $sessionManager,
		private readonly UsageFormatter $formatter = new UsageFormatter(),
		private readonly ArgumentBinder $binder = new ArgumentBinder(),
		private readonly array $hiddenTools = [],
		?SchemaValidator $schemaValidator = null,
		private $stdout = \STDOUT,
		private $stderr = \STDERR,
	) {
		$this->schemaValidator = $schemaValidator ?? new SchemaValidator();
	}

	/**
	 * @return int a process exit code: 0 ok, 1 the tool failed, 2 the command line was wrong
	 */
	public function run(ParsedArgs $args): int {
		if ($args->wantsList) {
			$this->write($this->formatter->listing($this->tools()));

			return 0;
		}

		if (null === $args->tool) {
			$this->write($this->formatter->globalHelp($this->tools()));

			return 0;
		}

		try {
			$reference = $this->registry->getTool($args->tool);
		} catch (ToolNotFoundException) {
			$this->fail(\sprintf('Unknown tool "%s". Run --help to see what this server offers.', $args->tool));

			return 2;
		}

		if ($args->wantsHelp) {
			$this->write($this->formatter->toolHelp($reference->tool));

			return 0;
		}

		if (\in_array($args->tool, $this->hiddenTools, true)) {
			$this->fail(\sprintf('"%s" can only be called by an MCP client, not from the command line.', $args->tool));

			return 2;
		}

		try {
			$arguments = $this->binder->bind($reference->tool->inputSchema, $args);
		} catch (UsageError $e) {
			$this->fail($e->getMessage());
			$this->fail($this->formatter->usage($reference->tool));

			return 2;
		}

		// The same validation a client's call would get. The binder has already
		// coerced types, so this is what catches the rest of the schema. Arguments
		// are a JSON object, but a PHP array here (and `[]` when empty, which the
		// validator reads as a list) — the SDK's CallToolHandler casts the same way.
		$errors = $this->schemaValidator->validateAgainstJsonSchema((object) $arguments, $reference->tool->inputSchema);

		if ([] !== $errors) {
			foreach ($errors as $error) {
				$pointer = trim((string) ($error['pointer'] ?? ''), '/');
				$this->fail(('' !== $pointer ? $pointer.': ' : '').(string) ($error['message'] ?? 'invalid value'));
			}

			$this->fail($this->formatter->usage($reference->tool));

			return 2;
		}

		$session = $this->sessionManager->create();
		$request = new CallToolRequest($reference->tool->name, $arguments);
		$protocol_version = (new RequestContext($session, $request))->getProtocolVersion();

		$arguments['_session'] = $session;
		$arguments['_request'] = $request;

		try {
			$result = $this->referenceHandler->handle($reference, $arguments);
		} catch (ToolCallException $e) {
			$this->fail($e->getMessage());

			return 1;
		} catch (RegistryException $e) {
			// Arguments the reference handler couldn't cast: a client gets an
			// invalid-params error, which from a shell is a usage error.
			if (!$e->isInvalidParams()) {
				$this->fail(\sprintf('%s: %s', $e::class, $e->getMessage()));

				return 1;
			}

			$this->fail($e->getMessage());
			$this->fail($this->formatter->usage($reference->tool));

			return 2;
		} catch (\Throwable $e) {
			$this->fail(\sprintf('%s: %s', $e::class, $e->getMessage()));

			return 1;
		}

		if ($result instanceof InputRequiredResult) {
			// A client would be asked to supply more input and retry; a shell
			// can't answer.
			$this->fail(\sprintf('"%s" asked the client for more input, which the command line cannot supply.', $reference->tool->name));

			return 1;
		}

		if (!$result instanceof CallToolResult) {
			$structured = $reference->extractStructuredContent($result, $protocol_version);

			// As the SDK sends it: a null or scalar structuredContent is carried in
			// content as its JSON.
			$content = null === $structured || \is_scalar($structured)
				? [new TextContent(json_encode($structured, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE))]
				: $reference->formatResult($result);
			$result = new CallToolResult($content, structuredContent: $structured);
		}

		$output_error = $this->outputSchemaError($reference->tool, $result);

		if (null !== $output_error) {
			$this->fail($output_error);

			return 1;
		}

		foreach ($result->content as $content) {
			$this->write(($content instanceof TextContent ? $content->text : json_encode($content, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES))."\n");
		}

		return $result->isError ? 1 : 0;
	}

	/**
	 * What the SDK reports instead of a result whose structuredContent doesn't
	 * match the tool's outputSchema — a client gets that as an error result, so
	 * the shell does too.
	 *
	 * @return ?string the message, or null when there is nothing to report
	 */
	private function outputSchemaError(Tool $tool, CallToolResult $result): ?string {
		if (null === $tool->outputSchema || $result->isError || !$result->hasStructuredContent()) {
			return null;
		}

		// Validated as it is sent, so JsonSerializable and `{}` vs `[]` count.
		$sent = json_decode(json_encode($result->structuredContent, \JSON_THROW_ON_ERROR), false, 512, \JSON_THROW_ON_ERROR);
		$errors = $this->schemaValidator->validateAgainstJsonSchema($sent, $tool->outputSchema);

		if ([] === $errors) {
			return null;
		}

		$messages = array_map(
			static function (array $error): string {
				$pointer = (string) ($error['pointer'] ?? '');

				return ('/' !== $pointer && '' !== $pointer ? "Property '{$pointer}': " : '').(string) ($error['message'] ?? 'invalid value');
			},
			$errors,
		);

		return \sprintf("Invalid structured output for tool '%s': %s", $tool->name, implode('; ', $messages));
	}

	/**
	 * Every registered tool, following the registry's pagination to the end.
	 *
	 * @return list<Tool>
	 */
	private function tools(): array {
		$tools = [];
		$cursor = null;

		do {
			$page = $this->registry->getTools(cursor: $cursor);

			foreach ($page->references as $tool) {
				if ($tool instanceof Tool) {
					$tools[] = $tool;
				}
			}

			$cursor = $page->nextCursor;
		} while (null !== $cursor);

		return $tools;
	}

	private function write(string $text): void {
		fwrite($this->stdout, $text);
	}

	private function fail(string $message): void {
		fwrite($this->stderr, $message."\n");
	}
}
