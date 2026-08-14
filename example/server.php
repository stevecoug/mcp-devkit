#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__.'/../vendor/autoload.php';

use McpDevkit\Devkit;
use Psr\Log\AbstractLogger;

// STDOUT carries the protocol on a stdio server, so logs go to STDERR.
$logger = new class extends AbstractLogger {
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        fwrite(\STDERR, \sprintf("[%s] %s\n", strtoupper((string) $level), (string) $message));
    }
};

$devkit = Devkit::create('Example MCP', '0.1.0')
    ->setLogger($logger)
    ->instructions('An example server. Tools here are illustrative — always_fails throws on purpose.')
    ->discover(__DIR__.'/src')
    ->build();

exit($devkit->run($argv));
