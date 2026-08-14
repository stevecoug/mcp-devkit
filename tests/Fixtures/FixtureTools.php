<?php

declare(strict_types=1);

namespace McpDevkit\Tests\Fixtures;

use Mcp\Capability\Attribute\McpTool;

/**
 * Lives in a second discovery root so DevkitTest can prove that discover() with
 * more than one directory finds tools in all of them.
 */
final class FixtureTools
{
    /**
     * Shout a word.
     *
     * @param string $word the word to shout
     */
    #[McpTool(name: 'shout')]
    public function shout(string $word): string
    {
        return strtoupper($word).'!';
    }
}
