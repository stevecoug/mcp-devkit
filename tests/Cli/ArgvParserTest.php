<?php

declare(strict_types=1);

namespace McpDevkit\Tests\Cli;

use McpDevkit\Cli\ArgvParser;
use McpDevkit\Cli\UsageError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ArgvParser::class)]
final class ArgvParserTest extends TestCase
{
    private ArgvParser $parser;

    protected function setUp(): void
    {
        $this->parser = new ArgvParser();
    }

    public function testBareInvocationIsServeMode(): void
    {
        $args = $this->parser->parse(['server.php']);

        $this->assertTrue($args->isServeMode());
        $this->assertNull($args->tool);
    }

    public function testGlobalFlagsAreNotServeMode(): void
    {
        $this->assertTrue($this->parser->parse(['server.php', '--help'])->wantsHelp);
        $this->assertTrue($this->parser->parse(['server.php', '--list'])->wantsList);
        $this->assertFalse($this->parser->parse(['server.php', '--help'])->isServeMode());
    }

    public function testFirstNonFlagTokenIsTheTool(): void
    {
        $args = $this->parser->parse(['server.php', 'add', '2', '3']);

        $this->assertSame('add', $args->tool);
        $this->assertSame(['2', '3'], $args->positional);
    }

    public function testHelpAfterAToolAsksForThatToolsHelp(): void
    {
        $args = $this->parser->parse(['server.php', 'add', '--help']);

        $this->assertSame('add', $args->tool);
        $this->assertTrue($args->wantsHelp);
    }

    public function testNamedValuesUseEquals(): void
    {
        $args = $this->parser->parse(['server.php', 'list', '--project=1', '--status=open']);

        $this->assertSame(['project' => '1', 'status' => 'open'], $args->named);
        $this->assertSame([], $args->positional);
    }

    public function testBareFlagIsTrue(): void
    {
        $args = $this->parser->parse(['server.php', 'echo', '--shout']);

        $this->assertSame(['shout' => true], $args->named);
    }

    public function testRepeatedFlagCollectsIntoAList(): void
    {
        $args = $this->parser->parse(['server.php', 'tag', '--tag=a', '--tag=b', '--tag=c']);

        $this->assertSame(['tag' => ['a', 'b', 'c']], $args->named);
    }

    public function testValueMayContainEquals(): void
    {
        $args = $this->parser->parse(['server.php', 'run', '--query=a=b']);

        $this->assertSame(['query' => 'a=b'], $args->named);
    }

    public function testPositionalsAndNamedMixFreely(): void
    {
        $args = $this->parser->parse(['server.php', 'echo', 'hi', '--times=3']);

        $this->assertSame('echo', $args->tool);
        $this->assertSame(['hi'], $args->positional);
        $this->assertSame(['times' => '3'], $args->named);
    }

    public function testDoubleDashStopsFlagParsing(): void
    {
        $args = $this->parser->parse(['server.php', 'echo', '--', '--not-a-flag']);

        $this->assertSame(['--not-a-flag'], $args->positional);
        $this->assertSame([], $args->named);
    }

    public function testNegativeNumbersArePositional(): void
    {
        $args = $this->parser->parse(['server.php', 'add', '-5', '3']);

        $this->assertSame(['-5', '3'], $args->positional);
    }

    public function testUnknownGlobalOptionIsRejected(): void
    {
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage('Unknown option "--nope".');

        $this->parser->parse(['server.php', '--nope']);
    }
}
