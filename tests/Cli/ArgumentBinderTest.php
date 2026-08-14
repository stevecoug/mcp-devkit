<?php

declare(strict_types=1);

namespace McpDevkit\Tests\Cli;

use McpDevkit\Cli\ArgumentBinder;
use McpDevkit\Cli\ArgvParser;
use McpDevkit\Cli\UsageError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ArgumentBinder::class)]
final class ArgumentBinderTest extends TestCase
{
    /**
     * Shaped exactly like what mcp/sdk's SchemaGenerator emits for
     * listIssues(int $project, string $status = 'unresolved', int $limit = 20).
     */
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'project' => ['type' => 'integer', 'description' => 'id of the project'],
            'status' => ['type' => 'string', 'description' => 'issue status', 'default' => 'unresolved'],
            'limit' => ['type' => 'integer', 'description' => 'how many', 'default' => 20],
        ],
        'required' => ['project'],
    ];

    /**
     * @param list<string> $argv
     *
     * @return array<string, mixed>
     */
    private function bind(array $argv, array $schema = self::SCHEMA): array
    {
        return (new ArgumentBinder())->bind($schema, (new ArgvParser())->parse(['server.php', 'tool', ...$argv]));
    }

    public function testPositionalsFillInDeclarationOrder(): void
    {
        $this->assertSame(
            ['project' => 1, 'status' => 'resolved', 'limit' => 5],
            $this->bind(['1', 'resolved', '5']),
        );
    }

    public function testOmittedOptionalsAreAbsentSoHandlerDefaultsApply(): void
    {
        $this->assertSame(['project' => 1], $this->bind(['1']));
    }

    public function testNamedArgumentsWorkInAnyOrder(): void
    {
        $this->assertSame(
            ['limit' => 5, 'project' => 1],
            $this->bind(['--limit=5', '--project=1']),
        );
    }

    public function testPositionalsSkipWhatWasAlreadyNamed(): void
    {
        // --status is named, so the lone positional lands on project, not status.
        $this->assertSame(['status' => 'muted', 'project' => 7], $this->bind(['--status=muted', '7']));
    }

    public function testDashesInNamesMapToUnderscores(): void
    {
        $schema = ['type' => 'object', 'properties' => ['max_results' => ['type' => 'integer']]];

        $this->assertSame(['max_results' => 3], $this->bind(['--max-results=3'], $schema));
    }

    public function testMissingRequiredArgumentIsAUsageError(): void
    {
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage('Missing required argument "project".');

        $this->bind(['--limit=5']);
    }

    public function testUnknownArgumentListsTheValidOnes(): void
    {
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage('Valid arguments: project, status, limit.');

        $this->bind(['--nope=1']);
    }

    public function testTooManyPositionals(): void
    {
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage('this tool takes 3, got 4');

        $this->bind(['1', '2', '3', '4']);
    }

    public function testNoArgumentToolRejectsArgumentsClearly(): void
    {
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage('This tool takes no arguments.');

        $this->bind(['--anything=1'], ['type' => 'object', 'properties' => new \stdClass()]);
    }

    #[DataProvider('badValues')]
    public function testTypeMismatchesAreUsageErrors(string $argv, string $expected): void
    {
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage($expected);

        $this->bind([$argv]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badValues(): iterable
    {
        yield 'not a number' => ['--project=abc', 'expects a whole number, got "abc"'];
        yield 'float for int' => ['--project=1.5', 'expects a whole number, got "1.5"'];
        yield 'flag with no value' => ['--project', 'needs a value, as --project=<value>'];
    }

    public function testBooleansAcceptFlagsAndWords(): void
    {
        $schema = ['type' => 'object', 'properties' => ['shout' => ['type' => 'boolean']]];

        $this->assertSame(['shout' => true], $this->bind(['--shout'], $schema));
        $this->assertSame(['shout' => false], $this->bind(['--no-shout'], $schema));
        $this->assertSame(['shout' => true], $this->bind(['--shout=yes'], $schema));
        $this->assertSame(['shout' => false], $this->bind(['--shout=0'], $schema));
    }

    public function testNegationOnlyAppliesToBooleans(): void
    {
        // --no-status must not quietly become status=false on a string parameter.
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage('Unknown argument "--no-status".');

        $this->bind(['--no-status']);
    }

    public function testUnusableBooleanValue(): void
    {
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage('expects true or false, got "maybe"');

        $this->bind(['--shout=maybe'], ['type' => 'object', 'properties' => ['shout' => ['type' => 'boolean']]]);
    }

    public function testArraysComeFromRepeatedFlagsOrJson(): void
    {
        $schema = ['type' => 'object', 'properties' => ['tags' => ['type' => 'array', 'items' => ['type' => 'string']]]];

        $this->assertSame(['tags' => ['a', 'b']], $this->bind(['--tags=a', '--tags=b'], $schema));
        $this->assertSame(['tags' => ['a']], $this->bind(['--tags=a'], $schema));
        $this->assertSame(['tags' => ['a', 'b']], $this->bind(['--tags=["a","b"]'], $schema));
    }

    public function testArrayItemsAreCoercedToo(): void
    {
        $schema = ['type' => 'object', 'properties' => ['ids' => ['type' => 'array', 'items' => ['type' => 'integer']]]];

        $this->assertSame(['ids' => [1, 2]], $this->bind(['--ids=1', '--ids=2'], $schema));
    }

    public function testObjectsAreJson(): void
    {
        $schema = ['type' => 'object', 'properties' => ['filter' => ['type' => 'object']]];

        $this->assertSame(['filter' => ['a' => 1]], $this->bind(['--filter={"a":1}'], $schema));
    }

    public function testMalformedJsonIsAUsageError(): void
    {
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage('is not valid JSON');

        $this->bind(['--filter={oops}'], ['type' => 'object', 'properties' => ['filter' => ['type' => 'object']]]);
    }

    public function testEnumsAreValidated(): void
    {
        $schema = ['type' => 'object', 'properties' => ['sort' => ['type' => 'string', 'enum' => ['digest_order', 'last_seen']]]];

        $this->assertSame(['sort' => 'last_seen'], $this->bind(['--sort=last_seen'], $schema));

        $this->expectException(UsageError::class);
        $this->expectExceptionMessage('must be one of: digest_order, last_seen (got "nope")');

        $this->bind(['--sort=nope'], $schema);
    }

    public function testRepeatedFlagOnASingleValuedArgument(): void
    {
        $this->expectException(UsageError::class);
        $this->expectExceptionMessage('was given more than once but takes a single value');

        $this->bind(['--status=a', '--status=b']);
    }

    public function testNullableTypeUsesTheNonNullHalf(): void
    {
        $schema = ['type' => 'object', 'properties' => ['limit' => ['type' => ['integer', 'null']]]];

        $this->assertSame(['limit' => 5], $this->bind(['--limit=5'], $schema));
    }
}
