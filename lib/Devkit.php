<?php

declare(strict_types=1);

namespace McpDevkit;

use Mcp\Schema\Implementation;
use Mcp\Schema\ServerCapabilities;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Capability\Registry\Container;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Configuration;
use Mcp\Server\Handler\Request\InitializeHandler;
use Mcp\Server\Server;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\SessionManager;
use Mcp\Server\Session\SessionManagerInterface;
use Mcp\Server\Transport\StdioTransport;
use McpDevkit\Cli\ArgvParser;
use McpDevkit\Cli\CliRunner;
use McpDevkit\Cli\UsageError;
use McpDevkit\Cli\UsageFormatter;
use McpDevkit\Reload\ListChangedInitializeHandler;
use McpDevkit\Reload\ReloadBoot;
use McpDevkit\Reload\ReloadTool;
use Psr\Container\ContainerInterface;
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
final class Devkit {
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

	private ?ContainerInterface $container = null;

	private function __construct(
		private readonly string $name,
		private readonly string $version,
	) {
		$this->logger = new NullLogger();
	}

	public static function create(string $name, string $version): self {
		return new self($name, $version);
	}

	/**
	 * Adds attribute-discovery roots for your #[McpTool] classes.
	 */
	public function discover(string ...$dirs): self {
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
	public function instructions(?string $instructions): self {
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
	public function filterTools(callable $predicate): self {
		$this->toolFilter = $predicate;

		return $this;
	}

	/**
	 * PSR-11 container the SDK resolves tool classes from, for tools whose
	 * constructors take arguments:
	 *
	 *     $container = new \Mcp\Server\Capability\Registry\Container();
	 *     $container->set(GmailTools::class, new GmailTools($imap, $config));
	 *
	 *     Devkit::create('Gmail MCP', '0.1.0')->container($container)->discover(__DIR__ . '/src');
	 *
	 * The SDK's own Container still autowires anything not set on it, so tools
	 * with no-argument constructors need no registration. Any other PSR-11
	 * container (PHP-DI, Symfony) works as well, provided it can build every
	 * discovered tool class.
	 *
	 * Registering built objects is safe across reload: reload re-execs the entry
	 * script, which builds them again from scratch.
	 */
	public function container(ContainerInterface $container): self {
		$this->container = $container;

		return $this;
	}

	/**
	 * PSR-3 logger for the server. Note that on a stdio server this must not write
	 * to STDOUT, which carries the protocol — log to STDERR or a file.
	 */
	public function setLogger(LoggerInterface $logger): self {
		$this->logger = $logger;

		return $this;
	}

	/**
	 * Builds the underlying SDK server. Discovery runs here, so tools are known by
	 * the time run() looks at argv.
	 */
	public function build(): self {
		// Over stdio the one session lives as long as the process. The store's
		// default TTL of an hour expires it under an idle client, and the SDK's
		// "Session not found" answer carries no id, so the client drops the pipe.
		$this->sessionManager = new SessionManager(new InMemorySessionStore(ttl: \PHP_INT_MAX), $this->logger);
		$this->registry = new Registry(logger: $this->logger);
		$container = $this->container ?? new Container();
		$this->referenceHandler = new ReferenceHandler($container);
		$this->reloadTool = new ReloadTool($this->entryScript());

		// toolsListChanged must be advertised at the ORIGINAL initialize: a client
		// only honors a later list_changed if it was promised here, and that
		// notification is the whole point of reload.
		$capabilities = new ServerCapabilities(
			tools: true,
			toolsListChanged: true,
			logging: true,
			// Supplying capabilities replaces the SDK's detection, which always
			// advertises completions. Without it a client never asks for one,
			// however the container is wired.
			completions: true,
		);
		$server_info = new Implementation(trim($this->name), trim($this->version));

		$builder = Server::builder()
			->setServerInfo($server_info->name, $server_info->version)
			// The builder resolves completion providers from its own container,
			// separately from the reference handler below, so both get this one.
			->setContainer($container)
			->setLogger($this->logger)
			->setInstructions($this->instructions)
			->setCapabilities($capabilities)
			// The SDK strips listChanged from every initialize result, so the
			// promise above would never reach the client without this.
			->addRequestHandler(new ListChangedInitializeHandler(
				new InitializeHandler(new Configuration($server_info, $capabilities, instructions: $this->instructions)),
				$capabilities,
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
	private function pruneFilteredTools(): void {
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
	public function run(array $argv): int {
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
	private function bootAfterReload(StdioTransport $transport): void {
		\assert(null !== $this->sessionManager);

		// The client did not re-initialize, so without a session of our own the SDK
		// rejects its next request with "A valid session id is REQUIRED" — and with
		// one that lacks what initialize recorded, refuses it as nobody's session.
		$session = $this->sessionManager->create();
		$carried = getenv(ReloadBoot::ENV_SESSION);
		ReloadBoot::restoreSession($session, false === $carried ? null : $carried);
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
	private function entryScript(): ?string {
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
	private static function splitDiscoveryPaths(array $dirs): array {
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
	private static function commonPrefix(array $dirs): string {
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
