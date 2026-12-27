<?php

declare(strict_types=1);

/**
 * A server whose tool and completion provider both need constructor arguments,
 * for ServeTest to drive over a real pipe. Lives outside every discovery root.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Mcp\Server\Capability\Registry\Container;
use McpDevkit\Devkit;
use McpDevkit\Tests\InjectedFixtures\GreeterTools;
use McpDevkit\Tests\InjectedFixtures\NameCompletions;

$container = new Container();
$container->set(GreeterTools::class, new GreeterTools('Howdy'));
$container->set(NameCompletions::class, new NameCompletions(['Jefe', 'Jane', 'Bob']));

exit(Devkit::create('Injected MCP', '0.0.1')
	->container($container)
	->discover(__DIR__ . '/../InjectedFixtures')
	->build()
	->run($argv));
