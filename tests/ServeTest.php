<?php

declare(strict_types=1);

namespace McpDevkit\Tests;

use McpDevkit\Devkit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Drives the example server as a real subprocess over a real stdio pipe.
 *
 * Serve mode blocks on stdin, so it can't be exercised in-process. Everything
 * asserted here is what an MCP client would actually receive.
 */
#[CoversClass(Devkit::class)]
final class ServeTest extends TestCase {
	private const SERVER = __DIR__.'/../example/server.php';
	private const INJECTED_SERVER = __DIR__.'/Servers/injected-server.php';

	public function testInitializeCarriesTheServerInstructions(): void {
		$result = $this->initialize()['result'];

		$this->assertArrayHasKey('instructions', $result);
		$this->assertStringContainsString('always_fails throws on purpose', $result['instructions']);
	}

	public function testInitializeAdvertisesToolsListChanged(): void {
		// Without this promised up front, a client ignores the list_changed that
		// reload sends afterwards — so reload silently stops working.
		$this->assertTrue($this->initialize()['result']['capabilities']['tools']['listChanged']);
	}

	public function testInitializeReportsTheServerIdentity(): void {
		$info = $this->initialize()['result']['serverInfo'];

		$this->assertSame('Example MCP', $info['name']);
		$this->assertSame('0.1.0', $info['version']);
	}

	public function testToolsAreCallableOverTheWire(): void {
		$frames = $this->exchange([
			self::initializeFrame(),
			['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
			['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
				'name' => 'add',
				'arguments' => ['a' => 40, 'b' => 2],
			]],
		]);

		$this->assertSame('42', $frames[1]['result']['content'][0]['text']);
		$this->assertFalse($frames[1]['result']['isError']);
	}

	public function testInitializeAdvertisesCompletions(): void {
		// Clients only send completion/complete to a server that promised it.
		$this->assertArrayHasKey('completions', $this->initialize()['result']['capabilities']);
	}

	public function testToolRunsOnAContainerSuppliedInstanceOverTheWire(): void {
		$frames = $this->exchange([
			self::initializeFrame(),
			['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
			['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
				'name' => 'greet',
				'arguments' => ['name' => 'Jefe'],
			]],
		], self::INJECTED_SERVER);

		$this->assertSame('Howdy, Jefe', $frames[1]['result']['content'][0]['text']);
	}

	/**
	 * The SDK resolves completion providers through the builder's container, not
	 * the reference handler's. Both must be the one the caller supplied, or a
	 * provider with constructor arguments fails even though its tools work.
	 */
	public function testCompletionProvidersResolveThroughTheSameContainer(): void {
		$frames = $this->exchange([
			self::initializeFrame(),
			['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
			['jsonrpc' => '2.0', 'id' => 2, 'method' => 'completion/complete', 'params' => [
				'ref' => ['type' => 'ref/prompt', 'name' => 'greeting'],
				'argument' => ['name' => 'name', 'value' => 'J'],
			]],
		], self::INJECTED_SERVER);

		$this->assertArrayHasKey('result', $frames[1], 'completion failed: '.json_encode($frames[1]));
		$this->assertSame(['Jefe', 'Jane'], $frames[1]['result']['completion']['values']);
	}

	/**
	 * @return array<string, mixed> the decoded initialize response
	 */
	private function initialize(): array {
		return $this->exchange([self::initializeFrame()])[0];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function initializeFrame(): array {
		return [
			'jsonrpc' => '2.0',
			'id' => 1,
			'method' => 'initialize',
			'params' => [
				'protocolVersion' => '2025-06-18',
				'capabilities' => new \stdClass(),
				'clientInfo' => ['name' => 'phpunit', 'version' => '1.0'],
			],
		];
	}

	/**
	 * Sends frames, closes stdin so the server reaches EOF and exits, and decodes
	 * whatever it wrote back.
	 *
	 * @param list<array<string, mixed>> $frames
	 *
	 * @return list<array<string, mixed>>
	 */
	private function exchange(array $frames, string $server = self::SERVER): array {
		$process = proc_open(
			[\PHP_BINARY, $server],
			[['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
			$pipes,
		);

		$this->assertIsResource($process, 'could not start the example server');

		foreach ($frames as $frame) {
			fwrite($pipes[0], json_encode($frame, \JSON_THROW_ON_ERROR)."\n");
		}

		fclose($pipes[0]);
		$output = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		proc_close($process);

		$decoded = array_map(
			static fn (string $line): array => json_decode($line, true, 512, \JSON_THROW_ON_ERROR),
			array_values(array_filter(explode("\n", trim($output)), static fn (string $l): bool => '' !== trim($l))),
		);

		$this->assertNotEmpty($decoded, 'the server produced no output');

		return $decoded;
	}
}
