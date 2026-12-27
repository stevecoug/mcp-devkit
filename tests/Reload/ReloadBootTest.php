<?php

declare(strict_types=1);

namespace McpDevkit\Tests\Reload;

use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session;
use McpDevkit\Reload\ReloadBoot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReloadBoot::class)]
final class ReloadBootTest extends TestCase {
	public function testDetectsAReloadedProcess(): void {
		$this->assertTrue(ReloadBoot::isReload(['MCP_RELOAD' => '1']));
		$this->assertFalse(ReloadBoot::isReload(['MCP_RELOAD' => '0']));
		$this->assertFalse(ReloadBoot::isReload([]));
	}

	public function testAnswersThePendingCallThenAnnouncesTheNewToolList(): void {
		$lines = ReloadBoot::lines('7');

		$this->assertCount(2, $lines);

		$response = json_decode($lines[0], true);
		$this->assertSame(7, $response['id']);
		$this->assertFalse($response['result']['isError']);
		$this->assertSame(ReloadBoot::MESSAGE, $response['result']['content'][0]['text']);

		// Order matters: the client should see its call resolved before being told
		// to refetch.
		$notification = json_decode($lines[1], true);
		$this->assertSame('notifications/tools/list_changed', $notification['method']);
		$this->assertArrayNotHasKey('id', $notification);
	}

	public function testPreservesTheJsonTypeOfTheRequestId(): void {
		$this->assertSame(7, json_decode(ReloadBoot::lines('7')[0], true)['id']);
		$this->assertSame('7', json_decode(ReloadBoot::lines('"7"')[0], true)['id']);
	}

	public function testStillAnnouncesTheToolListWithNoCallToAnswer(): void {
		foreach ([null, ''] as $request_id) {
			$lines = ReloadBoot::lines($request_id);

			$this->assertCount(1, $lines);
			$this->assertSame('notifications/tools/list_changed', json_decode($lines[0], true)['method']);
		}
	}

	public function testEveryLineIsASingleNewlineTerminatedFrame(): void {
		foreach (ReloadBoot::lines('1') as $line) {
			$this->assertStringEndsWith("\n", $line);
			$this->assertSame(1, substr_count($line, "\n"));
		}
	}

	public function testCarriesWhatInitializeRecordedAndNothingElse(): void {
		$session = self::session();
		$session->set('client_info', ['name' => 'phpunit', 'version' => '1.0']);
		$session->set('client_capabilities', ['elicitation' => []]);
		$session->set('protocol_version', '2025-06-18');
		$session->set('initialized', true);
		$session->set('_mcp.logging_level', 'debug');
		$session->set('_mcp.principal', null);
		// Request-scoped state: meaningless once the exec ends every request.
		$session->set('_mcp.pending_requests', ['x' => []]);
		$session->set('tool_scratch', 'mine');

		$carried = ReloadBoot::carriedSession($session);

		$this->assertSame([
			'client_info' => ['name' => 'phpunit', 'version' => '1.0'],
			'client_capabilities' => ['elicitation' => []],
			'protocol_version' => '2025-06-18',
			'initialized' => true,
			'_mcp.logging_level' => 'debug',
			'_mcp.principal' => null,
		], $carried);
	}

	public function testCarriesOnlyTheKeysTheSessionHolds(): void {
		$session = self::session();
		$session->set('protocol_version', '2025-06-18');

		$this->assertSame(['protocol_version' => '2025-06-18'], ReloadBoot::carriedSession($session));
	}

	public function testRestoresTheCarriedKeysThroughTheEnvironmentEncoding(): void {
		$old = self::session();
		$old->set('client_capabilities', ['sampling' => [], 'elicitation' => []]);
		$old->set('protocol_version', '2025-06-18');
		$old->set('_mcp.logging_level', 'warning');
		$old->set('_mcp.principal', null);

		$new = self::session();
		ReloadBoot::restoreSession($new, json_encode((object) ReloadBoot::carriedSession($old)));

		$this->assertSame(['sampling' => [], 'elicitation' => []], $new->get('client_capabilities'));
		$this->assertSame('2025-06-18', $new->get('protocol_version'));
		$this->assertSame('warning', $new->get('_mcp.logging_level'));
		$this->assertTrue($new->has('_mcp.principal'));
		$this->assertNull($new->get('_mcp.principal', 'unset'));
	}

	public function testRestoresOnlyCarriedKeys(): void {
		// The variable is in the environment of every process the server starts, so
		// it must not become a way to plant arbitrary session state.
		$session = self::session();
		ReloadBoot::restoreSession($session, json_encode(['_mcp.pending_requests' => ['x' => []], 'protocol_version' => '2025-06-18']));

		$this->assertFalse($session->has('_mcp.pending_requests'));
		$this->assertSame('2025-06-18', $session->get('protocol_version'));
	}

	/**
	 * Without the principal the SDK refuses the session as nobody's, so it is set
	 * whatever arrived.
	 */
	public function testAlwaysRecordsTheNullPrincipal(): void {
		foreach ([null, '', 'not json', '"a string"', '{}'] as $carried) {
			$session = self::session();
			ReloadBoot::restoreSession($session, $carried);

			$this->assertTrue($session->has('_mcp.principal'), 'for '.var_export($carried, true));
			$this->assertNull($session->get('_mcp.principal', 'unset'));
		}
	}

	private static function session(): Session {
		return new Session(new InMemorySessionStore());
	}
}
