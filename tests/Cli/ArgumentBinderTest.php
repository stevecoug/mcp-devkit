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
final class ArgumentBinderTest extends TestCase {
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
	 * Shaped exactly like what mcp/sdk's SchemaGenerator emits for
	 * createDeal(string $id, ?string $note = null, #[Schema(type: 'object')] ?array $extra = null,
	 * #[Schema(type: 'object')] ?array $value = null). The explicit #[Schema] drops
	 * "null" from the type, leaving only the null default to say the parameter is
	 * optional.
	 */
	private const NULLABLE_SCHEMA = [
		'type' => 'object',
		'properties' => [
			'id' => ['type' => 'string'],
			'note' => ['type' => ['null', 'string'], 'default' => null],
			'extra' => ['type' => 'object', 'default' => null],
			'value' => ['type' => 'object', 'default' => null],
		],
		'required' => ['id'],
	];

	/**
	 * @param list<string> $argv
	 *
	 * @return array<string, mixed>
	 */
	private function bind(array $argv, array $schema = self::SCHEMA): array {
		return (new ArgumentBinder())->bind($schema, (new ArgvParser())->parse(['server.php', 'tool', ...$argv]));
	}

	public function testPositionalsFillInDeclarationOrder(): void {
		$this->assertSame(
			['project' => 1, 'status' => 'resolved', 'limit' => 5],
			$this->bind(['1', 'resolved', '5']),
		);
	}

	public function testOmittedOptionalsAreAbsentSoHandlerDefaultsApply(): void {
		$this->assertSame(['project' => 1], $this->bind(['1']));
	}

	public function testNamedArgumentsWorkInAnyOrder(): void {
		$this->assertSame(
			['limit' => 5, 'project' => 1],
			$this->bind(['--limit=5', '--project=1']),
		);
	}

	public function testPositionalsSkipWhatWasAlreadyNamed(): void {
		// --status is named, so the lone positional lands on project, not status.
		$this->assertSame(['status' => 'muted', 'project' => 7], $this->bind(['--status=muted', '7']));
	}

	public function testDashesInNamesMapToUnderscores(): void {
		$schema = ['type' => 'object', 'properties' => ['max_results' => ['type' => 'integer']]];

		$this->assertSame(['max_results' => 3], $this->bind(['--max-results=3'], $schema));
	}

	public function testMissingRequiredArgumentIsAUsageError(): void {
		$this->expectException(UsageError::class);
		$this->expectExceptionMessage('Missing required argument "project".');

		$this->bind(['--limit=5']);
	}

	public function testUnknownArgumentListsTheValidOnes(): void {
		$this->expectException(UsageError::class);
		$this->expectExceptionMessage('Valid arguments: project, status, limit.');

		$this->bind(['--nope=1']);
	}

	public function testTooManyPositionals(): void {
		$this->expectException(UsageError::class);
		$this->expectExceptionMessage('this tool takes 3, got 4');

		$this->bind(['1', '2', '3', '4']);
	}

	public function testNoArgumentToolRejectsArgumentsClearly(): void {
		$this->expectException(UsageError::class);
		$this->expectExceptionMessage('This tool takes no arguments.');

		$this->bind(['--anything=1'], ['type' => 'object', 'properties' => new \stdClass()]);
	}

	#[DataProvider('badValues')]
	public function testTypeMismatchesAreUsageErrors(string $argv, string $expected): void {
		$this->expectException(UsageError::class);
		$this->expectExceptionMessage($expected);

		$this->bind([$argv]);
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function badValues(): iterable {
		yield 'not a number' => ['--project=abc', 'expects a whole number, got "abc"'];
		yield 'float for int' => ['--project=1.5', 'expects a whole number, got "1.5"'];
		yield 'flag with no value' => ['--project', 'needs a value, as --project=<value>'];
	}

	public function testBooleansAcceptFlagsAndWords(): void {
		$schema = ['type' => 'object', 'properties' => ['shout' => ['type' => 'boolean']]];

		$this->assertSame(['shout' => true], $this->bind(['--shout'], $schema));
		$this->assertSame(['shout' => false], $this->bind(['--no-shout'], $schema));
		$this->assertSame(['shout' => true], $this->bind(['--shout=yes'], $schema));
		$this->assertSame(['shout' => false], $this->bind(['--shout=0'], $schema));
	}

	public function testNegationOnlyAppliesToBooleans(): void {
		// --no-status must not quietly become status=false on a string parameter.
		$this->expectException(UsageError::class);
		$this->expectExceptionMessage('Unknown argument "--no-status".');

		$this->bind(['--no-status']);
	}

	public function testUnusableBooleanValue(): void {
		$this->expectException(UsageError::class);
		$this->expectExceptionMessage('expects true or false, got "maybe"');

		$this->bind(['--shout=maybe'], ['type' => 'object', 'properties' => ['shout' => ['type' => 'boolean']]]);
	}

	public function testArraysComeFromRepeatedFlagsOrJson(): void {
		$schema = ['type' => 'object', 'properties' => ['tags' => ['type' => 'array', 'items' => ['type' => 'string']]]];

		$this->assertSame(['tags' => ['a', 'b']], $this->bind(['--tags=a', '--tags=b'], $schema));
		$this->assertSame(['tags' => ['a']], $this->bind(['--tags=a'], $schema));
		$this->assertSame(['tags' => ['a', 'b']], $this->bind(['--tags=["a","b"]'], $schema));
	}

	public function testArrayItemsAreCoercedToo(): void {
		$schema = ['type' => 'object', 'properties' => ['ids' => ['type' => 'array', 'items' => ['type' => 'integer']]]];

		$this->assertSame(['ids' => [1, 2]], $this->bind(['--ids=1', '--ids=2'], $schema));
	}

	public function testObjectsAreJson(): void {
		$schema = ['type' => 'object', 'properties' => ['filter' => ['type' => 'object']]];

		$this->assertEquals(['filter' => (object) ['a' => 1]], $this->bind(['--filter={"a":1}'], $schema));
	}

	/**
	 * Decoded as a client's message is: objects are \stdClass at every depth, so
	 * the tool gets what it would over the wire, and `{}` is still an object for
	 * the schema validator rather than an empty PHP array it reads as a list.
	 */
	public function testJsonObjectsDecodeAsTheSdkDecodesThem(): void {
		$schema = ['type' => 'object', 'properties' => [
			'filter' => ['type' => 'object'],
			'rows' => ['type' => 'array'],
		]];

		$bound = $this->bind(['--filter={}', '--rows=[{"a":1}]'], $schema);

		$this->assertInstanceOf(\stdClass::class, $bound['filter']);
		$this->assertSame([], get_object_vars($bound['filter']));
		$this->assertIsList($bound['rows']);
		$this->assertInstanceOf(\stdClass::class, $bound['rows'][0]);
	}

	/**
	 * The usage line renders optionals as `[limit=20]`, so `limit=3` is a natural
	 * thing to type. Bound positionally it would silently become the text
	 * "limit=3" in whatever parameter came next.
	 */
	public function testAPositionalNamingAParameterIsRefused(): void {
		$schema = ['type' => 'object', 'properties' => [
			'repo' => ['type' => 'string', 'default' => ''],
			'limit' => ['type' => 'integer', 'default' => 20],
		]];

		$this->expectException(UsageError::class);
		$this->expectExceptionMessage('"limit=3" looks like a named argument: write --limit=3.');

		$this->bind(['limit=3'], $schema);
	}

	public function testThatTextStillGoesInByName(): void {
		$schema = ['type' => 'object', 'properties' => [
			'repo' => ['type' => 'string', 'default' => ''],
			'limit' => ['type' => 'integer', 'default' => 20],
		]];

		$this->assertSame(['repo' => 'limit=3'], $this->bind(['--repo=limit=3'], $schema));
	}

	public function testAnEqualsSignIsOrdinaryWhenThePrefixIsNoParameter(): void {
		$schema = ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]];

		$this->assertSame(['query' => 'a=b'], $this->bind(['a=b'], $schema));
	}

	public function testAJsonListIsNotAnObject(): void {
		$this->expectException(UsageError::class);
		$this->expectExceptionMessage('expects a JSON object');

		$this->bind(['--filter=[1,2]'], ['type' => 'object', 'properties' => ['filter' => ['type' => 'object']]]);
	}

	public function testMalformedJsonIsAUsageError(): void {
		$this->expectException(UsageError::class);
		$this->expectExceptionMessage('is not valid JSON');

		$this->bind(['--filter={oops}'], ['type' => 'object', 'properties' => ['filter' => ['type' => 'object']]]);
	}

	public function testEnumsAreValidated(): void {
		$schema = ['type' => 'object', 'properties' => ['sort' => ['type' => 'string', 'enum' => ['digest_order', 'last_seen']]]];

		$this->assertSame(['sort' => 'last_seen'], $this->bind(['--sort=last_seen'], $schema));

		$this->expectException(UsageError::class);
		$this->expectExceptionMessage('must be one of: digest_order, last_seen (got "nope")');

		$this->bind(['--sort=nope'], $schema);
	}

	public function testRepeatedFlagOnASingleValuedArgument(): void {
		$this->expectException(UsageError::class);
		$this->expectExceptionMessage('was given more than once but takes a single value');

		$this->bind(['--status=a', '--status=b']);
	}

	public function testNullableTypeUsesTheNonNullHalf(): void {
		$schema = ['type' => 'object', 'properties' => ['limit' => ['type' => ['integer', 'null']]]];

		$this->assertSame(['limit' => 5], $this->bind(['--limit=5'], $schema));
	}

	/**
	 * Writing `null` is the only way to skip past an optional parameter
	 * positionally, so it has to mean "leave this at its default". It is left out
	 * rather than bound to null: the schema may say only "object", and the SDK's
	 * validation would then refuse an explicit null that omitting it avoids.
	 */
	public function testLiteralNullSkipsPositionallyPastParametersThatDefaultToNull(): void {
		$this->assertEquals(
			['id' => 'abc', 'value' => (object) ['name' => 'Sewcore']],
			$this->bind(['abc', 'null', 'null', '{"name":"Sewcore"}'], self::NULLABLE_SCHEMA),
		);
	}

	/**
	 * Not an object-only rule: what SchemaGenerator emits for
	 * score(int $views, ?float $monthly_revenue = null) skips the same way.
	 */
	public function testLiteralNullSkipsANullableNumberToo(): void {
		$schema = [
			'type' => 'object',
			'properties' => [
				'views' => ['type' => 'integer'],
				'monthly_revenue' => ['type' => ['null', 'number'], 'default' => null],
			],
			'required' => ['views'],
		];

		$this->assertSame(['views' => 100], $this->bind(['100', 'null'], $schema));
	}

	public function testNamedLiteralNullIsOmittedToo(): void {
		$this->assertSame(['id' => 'abc'], $this->bind(['abc', '--value=null', '--note=null'], self::NULLABLE_SCHEMA));
	}

	/**
	 * A named null binds nothing, but naming the parameter still takes it out of
	 * the positional fill — otherwise the positionals after it would shift onto
	 * the very parameter the caller just addressed.
	 */
	public function testANamedNullStillClaimsItsParameterFromThePositionals(): void {
		$this->assertEquals(
			['id' => 'abc', 'value' => (object) ['a' => 1]],
			$this->bind(['--note=null', 'abc', 'null', '{"a":1}'], self::NULLABLE_SCHEMA),
		);
	}

	/**
	 * Required and nullable has no default to fall back on, so null is bound for
	 * real; the schema's type allows it, so validation accepts it.
	 */
	public function testLiteralNullBindsNullForARequiredNullableParameter(): void {
		$schema = ['type' => 'object', 'properties' => ['parent' => ['type' => ['string', 'null']]], 'required' => ['parent']];

		$this->assertSame(['parent' => null], $this->bind(['null'], $schema));
	}

	/**
	 * "null" is a perfectly good string, so a parameter that can't be null gets it
	 * as text.
	 */
	public function testNullStaysTextWhereTheParameterCannotBeNull(): void {
		$this->assertSame(['project' => 1, 'status' => 'null'], $this->bind(['1', 'null']));
	}
}
