<?php

declare(strict_types=1);

namespace McpDevkit\Tests\Cli;

use Mcp\Schema\Tool;
use McpDevkit\Cli\UsageFormatter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(UsageFormatter::class)]
final class UsageFormatterTest extends TestCase
{
    private UsageFormatter $formatter;

    protected function setUp(): void
    {
        $this->formatter = new UsageFormatter('server.php');
    }

    private static function listIssues(): Tool
    {
        return new Tool(
            'list_issues',
            null,
            [
                'type' => 'object',
                'properties' => [
                    'project' => ['type' => 'integer', 'description' => 'id of the project to list'],
                    'status' => ['type' => 'string', 'description' => 'unresolved, resolved or muted', 'default' => 'unresolved'],
                    'limit' => ['type' => 'integer', 'description' => 'maximum issues to return', 'default' => 20],
                ],
                'required' => ['project'],
            ],
            "List issues for a project.\n\nMore detail on a second line.",
            null,
        );
    }

    private static function ping(): Tool
    {
        return new Tool('ping', null, ['type' => 'object', 'properties' => new \stdClass()], 'Check liveness.', null);
    }

    public function testSignatureMarksRequiredAndShowsDefaults(): void
    {
        $this->assertSame(
            '<project> [status=unresolved] [limit=20]',
            $this->formatter->signature(self::listIssues()),
        );
    }

    public function testSignatureOfANoArgumentToolIsEmpty(): void
    {
        $this->assertSame('', $this->formatter->signature(self::ping()));
    }

    public function testUsageLineHasNoTrailingSpaceWithoutArguments(): void
    {
        $this->assertSame('Usage: server.php ping', $this->formatter->usage(self::ping()));
    }

    public function testToolHelpDescribesEveryArgument(): void
    {
        $help = $this->formatter->toolHelp(self::listIssues());

        $this->assertStringContainsString('Usage: server.php list_issues <project> [status=unresolved] [limit=20]', $help);
        $this->assertStringContainsString('List issues for a project.', $help);
        $this->assertStringContainsString('project  integer  (required)    id of the project to list', $help);
        $this->assertStringContainsString('status   string   = unresolved  unresolved, resolved or muted', $help);
        $this->assertStringContainsString('limit    integer  = 20          maximum issues to return', $help);
    }

    public function testToolHelpSaysSoWhenThereAreNoArguments(): void
    {
        $this->assertStringContainsString('This tool takes no arguments.', $this->formatter->toolHelp(self::ping()));
    }

    public function testToolHelpShowsEnumValuesInPlaceOfTheType(): void
    {
        $tool = new Tool(
            'sorted',
            null,
            ['type' => 'object', 'properties' => ['sort' => ['type' => 'string', 'enum' => ['digest_order', 'last_seen']]]],
            null,
            null,
        );

        $this->assertStringContainsString('digest_order|last_seen', $this->formatter->toolHelp($tool));
    }

    public function testGlobalHelpSummarizesEachToolOnOneLine(): void
    {
        $help = $this->formatter->globalHelp([self::listIssues(), self::ping()]);

        $this->assertStringContainsString('Usage: server.php <tool> [args...]', $help);
        $this->assertStringContainsString('list_issues <project> [status=unresolved] [limit=20]', $help);
        // Only the first line of a multi-line description belongs in the summary.
        $this->assertStringContainsString('List issues for a project.', $help);
        $this->assertStringNotContainsString('More detail on a second line.', $help);
        $this->assertStringContainsString('server.php --list', $help);
    }

    public function testGlobalHelpWithNoTools(): void
    {
        $this->assertStringContainsString('No tools are registered.', $this->formatter->globalHelp([]));
    }

    public function testListingPrintsTheRawSchema(): void
    {
        $listing = $this->formatter->listing([self::listIssues()]);

        $this->assertStringContainsString('list_issues', $listing);
        $this->assertStringContainsString('"maximum issues to return"', $listing);
        $this->assertStringContainsString('"required"', $listing);
    }
}
