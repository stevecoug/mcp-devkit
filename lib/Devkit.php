<?php

declare(strict_types=1);

namespace McpDevkit;

use Mcp\Capability\Registry;
use Mcp\Capability\Registry\Container;
use Mcp\Capability\Registry\ReferenceHandler;
use Mcp\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Capability\RegistryInterface;
use Mcp\Schema\ServerCapabilities;
use Mcp\Server;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\SessionManager;
use Mcp\Server\Session\SessionManagerInterface;
use Mcp\Server\Transport\StdioTransport;
use McpDevkit\Cli\ArgvParser;
use McpDevkit\Cli\CliRunner;
use McpDevkit\Cli\UsageError;
use McpDevkit\Cli\UsageFormatter;
use McpDevkit\Reload\ReloadBoot;
use McpDevkit\Reload\ReloadTool;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Wraps an mcp/sdk server with a reload tool and a command-line mode.
 *
 *     $devkit = Devkit::create('My MCP', '0.1.0')
 *         ->discover(__DIR__ . '/src')
 *         ->build();
 *
 *     exit($devkit->run($argv));
 *
 * The devkit owns two pieces of the SDK on purpose: the registry, so the CLI can
 * enumerate and invoke tools without a client, and the session manager, so a
 * reloaded process can seed the session its client still believes in.
 */
final class Devkit
{
    private const RELOAD_TOOL = 'reload';

    /** @var list<string> */
    private array $discoveryDirs = [];

    private LoggerInterface $logger;

    private ?string $instructions = null;

    private ?RegistryInterface $registry = null;

    private ?SessionManagerInterface $sessionManager = null;

    private ?ReferenceHandlerInterface $referenceHandler = null;

    private ?Server $server = null;

    private ?ReloadTool $reloadTool = null;

    /** @var (callable(string): bool)|null */
    private $toolFilter = null;

    private function __construct(
        private readonly string $name,
        private readonly string $version,
    ) {
        $this->logger = new NullLogger();
    }

    public static function create(string $name, string $version): self
    {
        return new self($name, $version);
    }

    /**
     * Adds attribute-discovery roots for your #[McpTool] classes.
     */
    public function discover(string ...$dirs): self
    {
        foreach ($dirs as $dir) {
            $this->discoveryDirs[] = rtrim($dir, \DIRECTORY_SEPARATOR);
        }

        return $this;
    }

    /**
     * Guidance for how to use this server, returned at initialize.
     *
     * Clients surface it alongside the tool list — Claude Code shows it as the
     * server's instructions — so it's the place for standing norms that apply to
     * every tool rather than to one, which a per-tool description can't express.
     */
    public function instructions(?string $instructions): self
    {
        $this->instructions = $instructions;

        return $this;
    }

    /**
     * Drops any discovered tool the predicate rejects, so it is absent from the
     * tool list rather than present and failing when called.
     *
     *     ->filterTools(fn (string $name): bool => $has_prod_creds || !str_contains($name, '_prod_'))
     *
     * The predicate runs at build() time against every tool name, and build() runs
     * again in the new process image after a reload — so a tool whose condition
     * became true mid-session appears on the next reload, without a client restart.
     *
     * The reload tool itself is never offered to the predicate: filtering it away
     * would disable the reload that is meant to bring the filtered tools back.
     *
     * @param callable(string): bool $predicate returns true to keep the tool
     */
    public function filterTools(callable $predicate): self
    {
        $this->toolFilter = $predicate;

        return $this;
    }

    /**
     * PSR-3 logger for the server. Note that on a stdio server this must not write
     * to STDOUT, which carries the protocol — log to STDERR or a file.
     */
    public function setLogger(LoggerInterface $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    /**
     * Builds the underlying SDK server. Discovery runs here, so tools are known by
     * the time run() looks at argv.
     */
    public function build(): self
    {
        $this->sessionManager = new SessionManager(new InMemorySessionStore(), $this->logger);
        $this->registry = new Registry(logger: $this->logger);
        $this->referenceHandler = new ReferenceHandler(new Container());
        $this->reloadTool = new ReloadTool($this->entryScript());

        $builder = Server::builder()
            ->setServerInfo($this->name, $this->version)
            ->setLogger($this->logger)
            ->setInstructions($this->instructions)
            // toolsListChanged must be advertised at the ORIGINAL initialize: a
            // client only honors a later list_changed if it was promised here, and
            // that notification is the whole point of reload.
            ->setCapabilities(new ServerCapabilities(
                tools: true,
                toolsListChanged: true,
                logging: true,
            ))
            // Owning both is what makes the rest work: the registry so the CLI can
            // reach the tools, the session manager so a reload can seed a session.
            // A registry set here is also loaded eagerly, so discovery is done by
            // the time build() returns.
            ->setRegistry($this->registry)
            ->setSession(sessionManager: $this->sessionManager)
            ->setReferenceHandler($this->referenceHandler)
            ->addTool(
                $this->reloadTool->reload(...),
                name: self::RELOAD_TOOL,
                description: 'Reload this MCP server so edits to its tool code take effect without restarting the client.',
            );

        if ([] !== $this->discoveryDirs) {
            [$basePath, $scanDirs] = self::splitDiscoveryPaths($this->discoveryDirs);
            $builder->setDiscovery($basePath, $scanDirs);
        }

        $this->server = $builder->build();

        $this->pruneFilteredTools();

        return $this;
    }

    /**
     * Applies the filterTools() predicate, after build() so that discovery has run
     * and every tool the client would see is known.
     *
     * Pruning the registry rather than skipping registration is what makes this
     * work for attribute-discovered tools, which the devkit never registers itself.
     * The registry the devkit owns has no loader of its own — the SDK loads it
     * eagerly at build precisely because it cannot inject one — so nothing runs
     * later that could put a pruned tool back.
     */
    private function pruneFilteredTools(): void
    {
        if (null === $this->toolFilter) {
            return;
        }

        \assert(null !== $this->registry);

        foreach ($this->registry->getTools()->references as $tool) {
            if (self::RELOAD_TOOL === $tool->name) {
                continue;
            }

            if (!($this->toolFilter)($tool->name)) {
                $this->registry->unregisterTool($tool->name);
            }
        }
    }

    /**
     * Runs whichever mode argv asks for: a tool from the command line, the reload
     * boot path, or serving over stdio.
     *
     * @param list<string> $argv
     *
     * @return int a process exit code
     */
    public function run(array $argv): int
    {
        if (null === $this->server) {
            $this->build();
        }

        \assert(null !== $this->server && null !== $this->registry && null !== $this->sessionManager && null !== $this->referenceHandler);

        try {
            $args = (new ArgvParser())->parse($argv);
        } catch (UsageError $e) {
            fwrite(\STDERR, $e->getMessage()."\n");

            return 2;
        }

        if (!$args->isServeMode()) {
            // php://output rather than the STDOUT constant: same destination for a
            // CLI process, but it passes through PHP's output layer, so callers
            // (tests included) can capture it.
            return (new CliRunner(
                $this->registry,
                $this->referenceHandler,
                $this->sessionManager,
                new UsageFormatter(basename($argv[0] ?? 'server.php')),
                hiddenTools: [self::RELOAD_TOOL],
                stdout: fopen('php://output', 'w'),
                stderr: fopen('php://stderr', 'w'),
            ))->run($args);
        }

        $transport = new StdioTransport(logger: $this->logger);

        if (ReloadBoot::isReload()) {
            $this->bootAfterReload($transport);
        }

        return (int) $this->server->run($transport);
    }

    /**
     * Picks up where the previous process image left off: the client is mid-session
     * and waiting on a reload call that no longer has anyone to answer it.
     */
    private function bootAfterReload(StdioTransport $transport): void
    {
        \assert(null !== $this->sessionManager);

        // The client did not re-initialize, so without a session of our own the SDK
        // rejects its next request with "A valid session id is REQUIRED".
        $session = $this->sessionManager->create();
        $session->save();
        $transport->setSessionId($session->getId());

        $requestId = getenv(ReloadBoot::ENV_REQUEST_ID);

        foreach (ReloadBoot::lines(false === $requestId ? null : $requestId) as $line) {
            fwrite(\STDOUT, $line);
        }

        fflush(\STDOUT);
    }

    /**
     * The script to re-exec on reload.
     */
    private function entryScript(): ?string
    {
        $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
        $resolved = '' !== $script ? realpath($script) : false;

        return false === $resolved ? null : $resolved;
    }

    /**
     * The SDK takes one discovery base plus directories relative to it, so the
     * absolute paths given to discover() are split back into that shape.
     *
     * @param list<string> $dirs
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function splitDiscoveryPaths(array $dirs): array
    {
        $basePath = self::commonPrefix($dirs);

        $scanDirs = array_map(
            static function (string $dir) use ($basePath): string {
                $relative = trim(substr($dir, \strlen($basePath)), \DIRECTORY_SEPARATOR);

                return '' === $relative ? '.' : $relative;
            },
            $dirs,
        );

        return [$basePath, array_values(array_unique($scanDirs))];
    }

    /**
     * @param list<string> $dirs
     */
    private static function commonPrefix(array $dirs): string
    {
        $segments = null;

        foreach ($dirs as $dir) {
            $parts = explode(\DIRECTORY_SEPARATOR, $dir);

            if (null === $segments) {
                $segments = $parts;
                continue;
            }

            $shared = [];

            foreach ($segments as $index => $segment) {
                if (($parts[$index] ?? null) !== $segment) {
                    break;
                }

                $shared[] = $segment;
            }

            $segments = $shared;
        }

        return implode(\DIRECTORY_SEPARATOR, $segments ?? []) ?: \DIRECTORY_SEPARATOR;
    }
}
