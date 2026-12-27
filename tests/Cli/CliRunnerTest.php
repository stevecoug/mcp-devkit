<?php

declare(strict_types=1);

namespace McpDevkit\Tests\Cli;

use Mcp\Schema\Page;
use Mcp\Schema\Tool;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\Capability\Registry\ToolReference;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Exception\ToolNotFoundException;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\SessionManager;
use McpDevkit\Cli\ArgvParser;
use McpDevkit\Cli\CliRunner;
use McpDevkit\Cli\UsageFormatter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CliRunner::class)]
final class CliRunnerTest extends TestCase {
	/** @var resource */
	private $stdout;

	/** @var resource */
	private $stderr;

	protected function setUp(): void {
		$this->stdout = fopen('php://memory', 'r+');
		$this->stderr = fopen('php://memory', 'r+');
	}

	public function testPrintsGlobalHelpWhenNoToolIsNamed(): void {
		$this->assertSame(0, $this->cli([]));
		$this->assertStringContainsString('Usage: server.php <tool> [args...]', $this->out());
		$this->assertStringContainsString('add <a> <b>', $this->out());
	}

	public function testListPrintsRawSchemas(): void {
		$this->assertSame(0, $this->cli(['--list']));
		$this->assertStringContainsString('"type": "integer"', $this->out());
	}

	public function testRunsAToolAndPrintsItsResult(): void {
		$this->assertSame(0, $this->cli(['add', '2', '3']));
		$this->assertSame("5\n", $this->out());
		$this->assertSame('', $this->err());
	}

	public function testToolHelpGoesToStdoutAndSucceeds(): void {
		$this->assertSame(0, $this->cli(['add', '--help']));
		$this->assertStringContainsString('Usage: server.php add <a> <b>', $this->out());
	}

	public function testUnknownToolIsAUsageError(): void {
		$this->assertSame(2, $this->cli(['nope']));
		$this->assertStringContainsString('Unknown tool "nope".', $this->err());
		$this->assertSame('', $this->out());
	}

	public function testBadArgumentPrintsTheReasonAndTheUsageLine(): void {
		$this->assertSame(2, $this->cli(['add', '2', 'x']));
		$this->assertStringContainsString('expects a whole number, got "x"', $this->err());
		$this->assertStringContainsString('Usage: server.php add <a> <b>', $this->err());
	}

	public function testHiddenToolsCannotBeInvokedFromTheShell(): void {
		$this->assertSame(2, $this->cli(['add', '2', '3'], hidden: ['add']));
		$this->assertStringContainsString('can only be called by an MCP client', $this->err());
	}

	public function testHiddenToolsStillHaveHelp(): void {
		// Hiding a tool from invocation shouldn't hide what it is.
		$this->assertSame(0, $this->cli(['add', '--help'], hidden: ['add']));
		$this->assertStringContainsString('Usage: server.php add', $this->out());
	}

	public function testAThrowingToolExitsOne(): void {
		$this->assertSame(1, $this->cli(['boom']));
		$this->assertStringContainsString('detonated', $this->err());
		$this->assertSame('', $this->out());
	}

	public function testSchemaConstraintsBeyondTypesAreEnforced(): void {
		// The binder coerces "5" to an int happily; only schema validation knows
		// the tool requires at least 10.
		$this->assertSame(2, $this->cli(['at_least_ten', '5']));
		$this->assertStringContainsString('Usage: server.php at_least_ten', $this->err());
	}

	public function testStructuredResultsArePrintedAsJson(): void {
		$this->assertSame(0, $this->cli(['pair']));
		$this->assertSame(['a' => 1], json_decode(trim($this->out()), true));
	}

	/**
	 * A client gets an error result for output that breaks the tool's own
	 * outputSchema, so the shell must not print it as a success.
	 */
	public function testOutputThatBreaksTheOutputSchemaFails(): void {
		$this->assertSame(1, $this->cli(['bad_pair']));
		$this->assertStringContainsString("Invalid structured output for tool 'bad_pair'", $this->err());
		$this->assertSame('', $this->out());
	}

	public function testOutputThatMatchesTheOutputSchemaSucceeds(): void {
		$this->assertSame(0, $this->cli(['good_pair']));
		$this->assertSame(['a' => 1], json_decode(trim($this->out()), true));
	}

	/**
	 * A value the reference handler can't cast is an invalid-params error to a
	 * client: the caller's mistake, not the tool's, so it exits as a usage error.
	 */
	public function testAnArgumentTheHandlerCannotCastIsAUsageError(): void {
		$this->assertSame(2, $this->cli(['wants_int', 'abc']));
		$this->assertStringContainsString('Parameter `n`', $this->err());
		$this->assertStringContainsString('Usage: server.php wants_int', $this->err());
	}

	/**
	 * Over the wire a JSON object reaches an untyped parameter as \stdClass; the
	 * shell must hand the tool the same thing.
	 */
	public function testAJsonObjectReachesTheToolAsTheSdkWouldPassIt(): void {
		$this->assertSame(0, $this->cli(['type_of', '{"a":1}']));
		$this->assertSame("stdClass\n", $this->out());
	}

	public function testFollowsRegistryPaginationToTheEnd(): void {
		$registry = $this->createStub(RegistryInterface::class);
		$registry->method('getTools')->willReturnCallback(
			static fn (?int $limit, ?string $cursor): Page => null === $cursor
				? new Page([self::tool('first')], 'more')
				: new Page([self::tool('second')], null),
		);

		$this->assertSame(0, $this->runWith($registry, []));

		$out = $this->out();
		$this->assertStringContainsString('first', $out);
		$this->assertStringContainsString('second', $out);
	}

	/**
	 * @param list<string> $argv
	 * @param list<string> $hidden
	 */
	private function cli(array $argv, array $hidden = []): int {
		return $this->runWith($this->registry(), $argv, $hidden);
	}

	/**
	 * @param list<string> $argv
	 * @param list<string> $hidden
	 */
	private function runWith(RegistryInterface $registry, array $argv, array $hidden = []): int {
		$runner = new CliRunner(
			$registry,
			new ReferenceHandler(),
			new SessionManager(new InMemorySessionStore()),
			new UsageFormatter('server.php'),
			hiddenTools: $hidden,
			stdout: $this->stdout,
			stderr: $this->stderr,
		);

		return $runner->run((new ArgvParser())->parse(['server.php', ...$argv]));
	}

	/**
	 * A registry holding a few real ToolReferences, so the run path is the real
	 * one: same reference handler, same result formatting.
	 */
	private function registry(): RegistryInterface {
		$no_args = ['type' => 'object', 'properties' => new \stdClass()];
		$pair_schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a']];

		$references = [
			'add' => new ToolReference(self::tool('add'), static fn (int $a, int $b): int => $a + $b),
			'boom' => new ToolReference(
				new Tool('boom', null, $no_args, 'Explode.', null),
				static fn (): string => throw new \RuntimeException('detonated'),
			),
			'pair' => new ToolReference(
				new Tool('pair', null, $no_args, 'Return a pair.', null),
				static fn (): array => ['a' => 1],
			),
			'good_pair' => new ToolReference(
				new Tool('good_pair', null, $no_args, 'Return a pair that matches.', null, outputSchema: $pair_schema),
				static fn (): array => ['a' => 1],
			),
			'bad_pair' => new ToolReference(
				new Tool('bad_pair', null, $no_args, 'Return a pair that does not match.', null, outputSchema: $pair_schema),
				static fn (): array => ['a' => 'one'],
			),
			'wants_int' => new ToolReference(
				// The schema says string, so the binder and validator let "abc"
				// through; only the handler's int cast refuses it.
				new Tool('wants_int', null, ['type' => 'object', 'properties' => ['n' => ['type' => 'string']], 'required' => ['n']], 'Mismatched.', null),
				static fn (int $n): int => $n,
			),
			'type_of' => new ToolReference(
				new Tool('type_of', null, ['type' => 'object', 'properties' => ['v' => ['type' => 'object']], 'required' => ['v']], 'Name the type.', null),
				static fn ($v): string => get_debug_type($v),
			),
			'at_least_ten' => new ToolReference(
				new Tool(
					'at_least_ten',
					null,
					[
						'type' => 'object',
						'properties' => ['n' => ['type' => 'integer', 'minimum' => 10]],
						'required' => ['n'],
					],
					'Wants a big number.',
					null,
				),
				static fn (int $n): int => $n,
			),
		];

		$registry = $this->createStub(RegistryInterface::class);
		$registry->method('getTools')->willReturn(
			new Page(array_map(static fn (ToolReference $r): Tool => $r->tool, array_values($references)), null),
		);
		$registry->method('getTool')->willReturnCallback(
			static fn (string $name): ToolReference => $references[$name]
				?? throw new ToolNotFoundException($name),
		);

		return $registry;
	}

	private static function tool(string $name): Tool {
		return new Tool(
			$name,
			null,
			[
				'type' => 'object',
				'properties' => [
					'a' => ['type' => 'integer', 'description' => 'first'],
					'b' => ['type' => 'integer', 'description' => 'second'],
				],
				'required' => ['a', 'b'],
			],
			'Add two numbers.',
			null,
		);
	}

	private function out(): string {
		rewind($this->stdout);

		return (string) stream_get_contents($this->stdout);
	}

	private function err(): string {
		rewind($this->stderr);

		return (string) stream_get_contents($this->stderr);
	}
}
