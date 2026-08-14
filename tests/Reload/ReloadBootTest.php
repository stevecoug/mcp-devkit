<?php

declare(strict_types=1);

namespace McpDevkit\Tests\Reload;

use McpDevkit\Reload\ReloadBoot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReloadBoot::class)]
final class ReloadBootTest extends TestCase
{
    public function testDetectsAReloadedProcess(): void
    {
        $this->assertTrue(ReloadBoot::isReload(['MCP_RELOAD' => '1']));
        $this->assertFalse(ReloadBoot::isReload(['MCP_RELOAD' => '0']));
        $this->assertFalse(ReloadBoot::isReload([]));
    }

    public function testAnswersThePendingCallThenAnnouncesTheNewToolList(): void
    {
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

    public function testPreservesTheJsonTypeOfTheRequestId(): void
    {
        $this->assertSame(7, json_decode(ReloadBoot::lines('7')[0], true)['id']);
        $this->assertSame('7', json_decode(ReloadBoot::lines('"7"')[0], true)['id']);
    }

    public function testStillAnnouncesTheToolListWithNoCallToAnswer(): void
    {
        foreach ([null, ''] as $requestId) {
            $lines = ReloadBoot::lines($requestId);

            $this->assertCount(1, $lines);
            $this->assertSame('notifications/tools/list_changed', json_decode($lines[0], true)['method']);
        }
    }

    public function testEveryLineIsASingleNewlineTerminatedFrame(): void
    {
        foreach (ReloadBoot::lines('1') as $line) {
            $this->assertStringEndsWith("\n", $line);
            $this->assertSame(1, substr_count($line, "\n"));
        }
    }
}
