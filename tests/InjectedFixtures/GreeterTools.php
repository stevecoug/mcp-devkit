<?php

declare(strict_types=1);

namespace McpDevkit\Tests\InjectedFixtures;

use Mcp\Server\Capability\Attribute\CompletionProvider;
use Mcp\Server\Capability\Attribute\McpPrompt;
use Mcp\Server\Capability\Attribute\McpTool;

/**
 * A tool class the SDK cannot autowire: its constructor takes a value that only
 * the server script knows. Kept in its own discovery root, away from Fixtures/,
 * so tests that don't supply a container never try to build it.
 */
final class GreeterTools {
	public function __construct(private readonly string $greeting) {
	}

	/**
	 * Greet someone.
	 *
	 * @param string $name who to greet
	 */
	#[McpTool(name: 'greet')]
	public function greet(string $name): string {
		return "{$this->greeting}, {$name}";
	}

	/**
	 * Only here to carry a completion provider; completing an argument never
	 * calls the prompt itself.
	 *
	 * @return list<array{role: string, content: string}>
	 */
	#[McpPrompt(name: 'greeting')]
	public function greeting(#[CompletionProvider(provider: NameCompletions::class)] string $name): array {
		return [['role' => 'user', 'content' => "Greet {$name}."]];
	}
}
