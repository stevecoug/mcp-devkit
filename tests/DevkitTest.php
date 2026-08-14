<?php

declare(strict_types=1);

namespace McpDevkit\Tests;

use McpDevkit\Devkit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers the facade end to end: real discovery, real registry, real handler.
 * Only the stdio serving path is out of reach here, since it blocks on a pipe.
 */
#[CoversClass(Devkit::class)]
final class DevkitTest extends TestCase
{
    private const EXAMPLES = __DIR__.'/../example/src';
    private const FIXTURES = __DIR__.'/Fixtures';

    public function testDiscoversToolsAndListsThemInHelp(): void
    {
        [$status, $output] = $this->cli(['server.php', '--help']);

        $this->assertSame(0, $status);
        $this->assertStringContainsString('add <a> <b>', $output);
        $this->assertStringContainsString('echo_message <message> [times=1] [shout=false]', $output);
    }

    public function testRegistersTheReloadToolWithoutBeingAsked(): void
    {
        [, $output] = $this->cli(['server.php', '--help']);

        $this->assertStringContainsString('reload', $output);
    }

    /**
     * The refusal goes to stderr, which ob_start() can't capture, so this test
     * prints one line during the run. That's expected output, not a failure.
     */
    public function testReloadIsNotInvokableFromTheCommandLine(): void
    {
        // It would re-exec into serve mode, which is meaningless from a shell.
        [$status] = $this->cli(['server.php', 'reload']);

        $this->assertSame(2, $status);
    }

    public function testRunsADiscoveredTool(): void
    {
        [$status, $output] = $this->cli(['server.php', 'add', '2', '3']);

        $this->assertSame(0, $status);
        $this->assertSame("5\n", $output);
    }

    public function testDiscoversAcrossEveryDirectoryGiven(): void
    {
        // Two roots with no common parent below the repo, so the base path and
        // relative scan dirs have to be worked out rather than assumed.
        [$status, $output] = $this->cli(['server.php', 'shout', 'hey'], [self::EXAMPLES, self::FIXTURES]);

        $this->assertSame(0, $status);
        $this->assertSame("HEY!\n", $output);

        [, $help] = $this->cli(['server.php', '--help'], [self::EXAMPLES, self::FIXTURES]);
        $this->assertStringContainsString('add <a> <b>', $help);
        $this->assertStringContainsString('shout <word>', $help);
    }

    public function testASingleDiscoveryDirectoryWorks(): void
    {
        [$status, $output] = $this->cli(['server.php', 'shout', 'hi'], [self::FIXTURES]);

        $this->assertSame(0, $status);
        $this->assertSame("HI!\n", $output);
    }

    public function testBuildIsImpliedWhenRunIsCalledDirectly(): void
    {
        $devkit = Devkit::create('Test MCP', '0.0.1')->discover(self::FIXTURES);

        ob_start();
        $status = $devkit->run(['server.php', 'shout', 'hi']);
        $output = (string) ob_get_clean();

        $this->assertSame(0, $status);
        $this->assertSame("HI!\n", $output);
    }

    /**
     * Also prints its stderr line during the run, for the reason above.
     */
    public function testUnknownGlobalOptionIsReportedNotThrown(): void
    {
        [$status] = $this->cli(['server.php', '--bogus']);

        $this->assertSame(2, $status);
    }

    /**
     * @param list<string> $argv
     * @param list<string> $dirs
     *
     * @return array{0: int, 1: string}
     */
    private function cli(array $argv, array $dirs = [self::EXAMPLES]): array
    {
        $devkit = Devkit::create('Test MCP', '0.0.1')->discover(...$dirs)->build();

        ob_start();

        try {
            $status = $devkit->run($argv);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$status, $output];
    }
}
