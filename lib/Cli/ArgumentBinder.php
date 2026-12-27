<?php

declare(strict_types=1);

namespace McpDevkit\Cli;

/**
 * Binds parsed argv to a tool's JSON input schema.
 *
 * Everything the CLI knows about a tool's arguments — their names, order, types,
 * enums and which are required — comes from the schema mcp/sdk generates from the
 * handler's signature and docblock. Nothing devkit-specific is declared anywhere.
 *
 * Pure: takes a plain schema array and a ParsedArgs, returns the argument bag or
 * throws UsageError. No registry, no I/O.
 */
final class ArgumentBinder {
	/**
	 * @param array<string, mixed> $inputSchema a JSON Schema of type "object"
	 *
	 * @return array<string, mixed> arguments keyed by parameter name; parameters the
	 *                              user omitted are absent, so the handler's own
	 *                              defaults apply
	 *
	 * @throws UsageError
	 */
	public function bind(array $inputSchema, ParsedArgs $args): array {
		$properties = self::properties($inputSchema);
		$bound = [];
		$named = [];

		foreach ($args->named as $key => $raw) {
			[$name, $value] = $this->resolveName((string) $key, $raw, $properties);
			$named[] = $name;
			$bound = $this->bindOne($bound, $name, $value, $properties[$name]);
		}

		// Positionals fill the parameters that weren't already named, in
		// declaration order — so `add 2 3` and `add --b=3 2` agree. Named, not
		// bound: a named `null` binds nothing but still claims its parameter.
		$unfilled = array_values(array_diff(array_keys($properties), $named));

		// The usage line shows optionals as `[limit=20]`, which invites typing
		// `limit=3` — that would bind the text "limit=3" to whichever parameter is
		// next, silently. A value that really is "name=..." still goes in by name.
		foreach ($args->positional as $raw) {
			$prefix = \is_string($raw) ? strstr($raw, '=', true) : false;

			if (false !== $prefix && \array_key_exists($prefix, $properties)) {
				throw new UsageError(\sprintf(
					'"%s" looks like a named argument: write --%s. To pass the text itself, name the parameter it is for, e.g. --%s=\'%s\'.',
					$raw,
					$raw,
					$unfilled[0] ?? $prefix,
					$raw,
				));
			}
		}

		if (\count($args->positional) > \count($unfilled)) {
			throw new UsageError(\sprintf(
				'Too many arguments: this tool takes %d, got %d.',
				\count($properties),
				\count($properties) - \count($unfilled) + \count($args->positional),
			));
		}

		foreach ($args->positional as $index => $raw) {
			$name = $unfilled[$index];
			$bound = $this->bindOne($bound, $name, $raw, $properties[$name]);
		}

		foreach (self::required($inputSchema) as $name) {
			if (!\array_key_exists($name, $bound)) {
				throw new UsageError(\sprintf('Missing required argument "%s".', $name));
			}
		}

		return $bound;
	}

	/**
	 * @param array<string, mixed> $inputSchema
	 *
	 * @return array<string, array<string, mixed>> property schemas, in declaration order
	 */
	public static function properties(array $inputSchema): array {
		// The SDK emits an empty object (not an empty array) for a no-argument tool.
		$properties = (array) ($inputSchema['properties'] ?? []);

		return array_map(static fn (mixed $schema): array => (array) $schema, $properties);
	}

	/**
	 * @param array<string, mixed> $inputSchema
	 *
	 * @return list<string>
	 */
	public static function required(array $inputSchema): array {
		return array_values((array) ($inputSchema['required'] ?? []));
	}

	/**
	 * Adds one argument to the bag.
	 *
	 * A literal `null` is the only way to skip past an optional parameter
	 * positionally, so where the parameter can be null it means exactly that:
	 * left out when its default is null, so the handler's default applies, and
	 * bound to a real null only when there is no default to fall back on. It is
	 * left out rather than bound in the first case because the schema may say
	 * only "object" — an explicit #[Schema] drops "null" from the type — and the
	 * SDK's validation would refuse a null that omitting it never sends.
	 * Anywhere else "null" is ordinary text.
	 *
	 * @param array<string, mixed> $bound
	 * @param array<string, mixed> $schema
	 *
	 * @return array<string, mixed>
	 */
	private function bindOne(array $bound, string $name, mixed $raw, array $schema): array {
		$defaults_to_null = \array_key_exists('default', $schema) && null === $schema['default'];

		if ('null' === $raw && ($defaults_to_null || self::typeAllowsNull($schema))) {
			if (!$defaults_to_null) {
				$bound[$name] = null;
			}

			return $bound;
		}

		$bound[$name] = $this->coerce($raw, $schema, $name);

		return $bound;
	}

	/**
	 * @param array<string, mixed> $schema
	 */
	private static function typeAllowsNull(array $schema): bool {
		$type = $schema['type'] ?? null;

		return 'null' === $type || (\is_array($type) && \in_array('null', $type, true));
	}

	/**
	 * Maps what the user typed to a parameter name, tolerating dashes for
	 * underscores and resolving --no-flag against boolean parameters.
	 *
	 * @param array<string, array<string, mixed>> $properties
	 *
	 * @return array{0: string, 1: string|bool|list<string>}
	 */
	private function resolveName(string $key, mixed $raw, array $properties): array {
		foreach ([$key, str_replace('-', '_', $key)] as $candidate) {
			if (\array_key_exists($candidate, $properties)) {
				return [$candidate, $raw];
			}
		}

		if (true === $raw && (str_starts_with($key, 'no-') || str_starts_with($key, 'no_'))) {
			$stripped = substr($key, 3);

			foreach ([$stripped, str_replace('-', '_', $stripped)] as $candidate) {
				if (isset($properties[$candidate]) && 'boolean' === self::typeOf($properties[$candidate])) {
					return [$candidate, false];
				}
			}
		}

		throw new UsageError(\sprintf(
			'Unknown argument "--%s".%s',
			$key,
			[] === $properties
				? ' This tool takes no arguments.'
				: ' Valid arguments: '.implode(', ', array_keys($properties)).'.',
		));
	}

	/**
	 * @param array<string, mixed> $schema
	 */
	private function coerce(mixed $raw, array $schema, string $name): mixed {
		if (isset($schema['enum']) && \is_array($schema['enum'])) {
			return $this->coerceEnum($raw, $schema['enum'], $name);
		}

		return match (self::typeOf($schema)) {
			'boolean' => $this->coerceBool($raw, $name),
			'integer' => $this->coerceInt($raw, $name),
			'number' => $this->coerceNumber($raw, $name),
			'string' => $this->scalar($raw, $name),
			'array' => $this->coerceArray($raw, $schema, $name),
			'object' => $this->coerceObject($raw, $name),
			// No usable type (mixed, or a union we don't narrow): pass it through
			// and let the SDK's schema validation have the final say.
			default => $raw,
		};
	}

	/**
	 * @param array<string, mixed> $schema
	 */
	private static function typeOf(array $schema): ?string {
		$type = $schema['type'] ?? null;

		if (\is_array($type)) {
			// A nullable parameter is ['string', 'null']; the useful half is the
			// one that isn't "null".
			$type = array_values(array_filter($type, static fn (mixed $t): bool => 'null' !== $t))[0] ?? null;
		}

		return \is_string($type) ? $type : null;
	}

	private function coerceBool(mixed $raw, string $name): bool {
		if (\is_bool($raw)) {
			return $raw;
		}

		$value = strtolower($this->scalar($raw, $name));

		if (\in_array($value, ['1', 'true', 'yes', 'on'], true)) {
			return true;
		}

		if (\in_array($value, ['0', 'false', 'no', 'off'], true)) {
			return false;
		}

		throw new UsageError(\sprintf('Argument "%s" expects true or false, got "%s".', $name, $value));
	}

	private function coerceInt(mixed $raw, string $name): int {
		$value = $this->scalar($raw, $name);

		if (1 !== preg_match('/^[+-]?\d+$/', $value)) {
			throw new UsageError(\sprintf('Argument "%s" expects a whole number, got "%s".', $name, $value));
		}

		return (int) $value;
	}

	private function coerceNumber(mixed $raw, string $name): float {
		$value = $this->scalar($raw, $name);

		if (!is_numeric($value)) {
			throw new UsageError(\sprintf('Argument "%s" expects a number, got "%s".', $name, $value));
		}

		return (float) $value;
	}

	/**
	 * @param array<string, mixed> $schema
	 *
	 * @return list<mixed>
	 */
	private function coerceArray(mixed $raw, array $schema, string $name): array {
		$items = (array) ($schema['items'] ?? []);

		// A flag repeated on the command line is already a list.
		if (\is_array($raw)) {
			return array_values(array_map(fn (mixed $item): mixed => $this->coerce($item, $items, $name), $raw));
		}

		$value = $this->scalar($raw, $name);

		if (str_starts_with(ltrim($value), '[')) {
			$decoded = $this->decodeJson($value, $name);

			if (!\is_array($decoded)) {
				throw new UsageError(\sprintf('Argument "%s" expects a JSON array.', $name));
			}

			return array_values($decoded);
		}

		// A single occurrence of a list-valued argument is a one-item list.
		return [$this->coerce($value, $items, $name)];
	}

	private function coerceObject(mixed $raw, string $name): \stdClass {
		$decoded = $this->decodeJson($this->scalar($raw, $name), $name);

		if (!$decoded instanceof \stdClass) {
			throw new UsageError(\sprintf('Argument "%s" expects a JSON object.', $name));
		}

		return $decoded;
	}

	/**
	 * @param list<mixed> $enum
	 */
	private function coerceEnum(mixed $raw, array $enum, string $name): mixed {
		$value = $this->scalar($raw, $name);

		foreach ($enum as $candidate) {
			if (\is_scalar($candidate) && (string) $candidate === $value) {
				return $candidate;
			}
		}

		throw new UsageError(\sprintf(
			'Argument "%s" must be one of: %s (got "%s").',
			$name,
			implode(', ', array_map(static fn (mixed $c): string => \is_scalar($c) ? (string) $c : json_encode($c), $enum)),
			$value,
		));
	}

	/**
	 * Decodes as the SDK decodes a client's message: JSON objects become
	 * \stdClass, so `{}` stays an object and a tool sees the same PHP value it
	 * would get over the wire. The SDK turns them into arrays for a parameter
	 * typed `array`; anything else gets them as they are.
	 */
	private function decodeJson(string $value, string $name): mixed {
		try {
			return json_decode($value, false, 512, \JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new UsageError(\sprintf('Argument "%s" is not valid JSON: %s', $name, $e->getMessage()));
		}
	}

	/**
	 * Narrows a raw argv value to a single string, rejecting the two shapes that
	 * can't become one: a repeated flag, and a bare flag given no value.
	 */
	private function scalar(mixed $raw, string $name): string {
		if (\is_array($raw)) {
			throw new UsageError(\sprintf('Argument "%s" was given more than once but takes a single value.', $name));
		}

		if (\is_bool($raw)) {
			throw new UsageError(\sprintf('Argument "%s" needs a value, as --%s=<value>.', $name, $name));
		}

		return (string) $raw;
	}
}
