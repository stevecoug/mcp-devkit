<?php

declare(strict_types=1);

namespace McpDevkit\Tests\InjectedFixtures;

use Mcp\Server\Capability\Completion\ProviderInterface;

/**
 * A completion provider the SDK cannot autowire, for proving that completions
 * resolve through the same container as tools do.
 */
final class NameCompletions implements ProviderInterface {
	/**
	 * @param list<string> $names
	 */
	public function __construct(private readonly array $names) {
	}

	public function getCompletions(string $currentValue): array {
		return array_values(array_filter(
			$this->names,
			static fn (string $name): bool => str_starts_with($name, $currentValue),
		));
	}
}
