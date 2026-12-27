<?php

declare(strict_types=1);

namespace McpDevkit\Tests\Reload;

use Mcp\Schema\Content\TextContent;
use McpDevkit\Reload\ExecutorInterface;
use McpDevkit\Reload\ReloadTool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReloadTool::class)]
final class ReloadToolTest extends TestCase {
	public function testCarriesTheWholeEnvironmentAcrossTheExec(): void {
		// The bug this guards against: pcntl_exec replaces the environment with
		// exactly what it is handed, so anything dropped here is gone from the
		// reloaded server — including the credentials it was started with.
		$executor = self::spy();

		(new ReloadTool(__FILE__, $executor))->reloadWith(1, ['API_TOKEN' => 'secret', 'PATH' => '/usr/bin']);

		$this->assertSame('secret', $executor->env['API_TOKEN']);
		$this->assertSame('/usr/bin', $executor->env['PATH']);
	}

	public function testFlagsTheReplacementProcessAsAReload(): void {
		$executor = self::spy();

		(new ReloadTool(__FILE__, $executor))->reloadWith(1, []);

		$this->assertSame('1', $executor->env['MCP_RELOAD']);
		$this->assertSame(__FILE__, $executor->script);
	}

	public function testPassesTheRequestIdOnWithItsJsonTypeIntact(): void {
		// An id that arrived as a number must go back as a number, or the client
		// won't match the response to its pending call.
		$numeric = self::spy();
		(new ReloadTool(__FILE__, $numeric))->reloadWith(7, []);
		$this->assertSame('7', $numeric->env['MCP_RELOAD_REQID']);

		$string = self::spy();
		(new ReloadTool(__FILE__, $string))->reloadWith('7', []);
		$this->assertSame('"7"', $string->env['MCP_RELOAD_REQID']);
	}

	public function testPassesTheCarriedSessionOnAsAJsonObject(): void {
		$executor = self::spy();

		(new ReloadTool(__FILE__, $executor))->reloadWith(1, [], ['protocol_version' => '2025-06-18', '_mcp.principal' => null]);

		$this->assertSame('{"protocol_version":"2025-06-18","_mcp.principal":null}', $executor->env['MCP_RELOAD_SESSION']);
	}

	public function testAnEmptySessionIsStillAnObject(): void {
		$executor = self::spy();

		(new ReloadTool(__FILE__, $executor))->reloadWith(1, []);

		$this->assertSame('{}', $executor->env['MCP_RELOAD_SESSION']);
	}

	public function testReportsWhenPcntlIsMissingInsteadOfFailingSilently(): void {
		$executor = new class implements ExecutorInterface {
			public function isAvailable(): bool {
				return false;
			}

			public function execute(string $script, array $env): bool {
				throw new \LogicException('must not be reached');
			}
		};

		$result = (new ReloadTool(__FILE__, $executor))->reloadWith(1, []);

		$this->assertTrue($result->isError);
		$this->assertStringContainsString('pcntl extension is not loaded', self::text($result->content));
	}

	public function testReportsAMissingEntryScript(): void {
		$result = (new ReloadTool(__DIR__.'/does-not-exist.php', self::spy()))->reloadWith(1, []);

		$this->assertTrue($result->isError);
		$this->assertStringContainsString('cannot locate the server entry script', self::text($result->content));
	}

	public function testAFailedExecReturnsAnError(): void {
		// execute() returning at all means the exec failed; on success it never does.
		$result = (new ReloadTool(__FILE__, self::spy()))->reloadWith(1, []);

		$this->assertTrue($result->isError);
		$this->assertStringContainsString('could not re-exec', self::text($result->content));
	}

	/**
	 * @return ExecutorInterface&object{script: ?string, env: array<string, string>}
	 */
	private static function spy(): object {
		return new class implements ExecutorInterface {
			public ?string $script = null;

			/** @var array<string, string> */
			public array $env = [];

			public function isAvailable(): bool {
				return true;
			}

			public function execute(string $script, array $env): bool {
				$this->script = $script;
				$this->env = $env;

				return false;
			}
		};
	}

	/**
	 * @param list<mixed> $content
	 */
	private static function text(array $content): string {
		$first = $content[0] ?? null;

		return $first instanceof TextContent ? $first->text : '';
	}
}
