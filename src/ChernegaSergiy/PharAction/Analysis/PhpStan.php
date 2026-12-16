<?php

/*
 *
 *  ____  _                 _        _   _
 * |  _ \| |__   __ _ _ __ / \   ___| |_(_) ___  _ __
 * | |_) | '_ \ / _` | '__/ _ \ / __| __| |/ _ \| '_ \
 * |  __/| | | | (_| | | / ___ \ (__| |_| | (_) | | | |
 * |_|   |_| |_|\__,_|_|/_/   \_\___|\__|_|\___/|_| |_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the CSSM Unlimited License v2.0.
 *
 * This license permits unlimited use, modification, and distribution
 * for any purpose while maintaining authorship attribution.
 *
 * The software is provided "as is" without warranty of any kind.
 *
 * @author Serhii Cherneha
 * @link https://chernega.eu.org/
 *
 *
 */

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Analysis;

use ChernegaSergiy\PharAction\BuildException;
use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Support\Paths;

/** Runs PHPStan against a project with PocketMine-MP, virions and Composer dependencies. */
final class PhpStan
{
    /** @var array<string, string> */
    private array $extractedPmmp = [];

    public function __construct(
        private readonly PmmpResolver $pmmp,
        private readonly Reporter $reporter,
        private readonly string $root,
        private readonly string $workDirectory,
        private readonly string $defaultLevel = '5',
        private readonly string $configOverride = '',
        private readonly string $pmmpVersion = '',
        private readonly ?string $binary = null,
        private readonly ?string $stubsDirectory = null,
        private readonly int $timeoutSeconds = 600,
        private readonly bool $failOnError = false
    ) {
        if ($this->timeoutSeconds < 0) {
            throw new BuildException("Invalid PHPStan timeout: {$this->timeoutSeconds}");
        }
    }

    /**
     * @param list<string> $apis
     * @param list<string> $scanDirectories
     * @param list<string> $extraBootstrapFiles
     */
    public function analyse(
        string $projectDirectory,
        array $apis,
        array $scanDirectories = [],
        ?string $vendorAutoload = null,
        array $extraBootstrapFiles = []
    ): int {
        $userConfig = $this->findConfig($projectDirectory);
        $srcDirectory = "$projectDirectory/src";
        if ($userConfig === null && !is_dir($srcDirectory)) {
            return 0;
        }

        $pmmpDirs = $this->pmmpScanDirectories($this->pmmp->resolve($apis, $this->pmmpVersion));
        $stage = $this->workDirectory . '/phpstan-' . bin2hex(random_bytes(6));
        mkdir($stage, 0700, true);

        $this->writeDefaults($stage, $srcDirectory, $userConfig);
        $this->writeConfig($stage, $userConfig, $pmmpDirs, $vendorAutoload, $scanDirectories, $extraBootstrapFiles);

        $output = $this->run($projectDirectory, "$stage/phpstan.neon");
        return $this->report($output['stdout'], $output['stderr'], $output['exit']);
    }

    public function lastPmmpLabel(): ?string
    {
        return $this->pmmp->lastLabel();
    }

    private function findConfig(string $projectDirectory): ?string
    {
        if ($this->configOverride !== '') {
            if (str_starts_with($this->configOverride, '/')) {
                if (!is_file($this->configOverride)) {
                    throw new BuildException("PHPStan config not found: {$this->configOverride}");
                }
                return $this->configOverride;
            }
            foreach ([$projectDirectory, $this->root] as $base) {
                $candidate = Paths::join($base, $this->configOverride);
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
            throw new BuildException("PHPStan config not found: {$this->configOverride}");
        }
        // The same names, in the same order, that PHPStan itself looks for.
        foreach (['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'] as $name) {
            if (is_file("$projectDirectory/$name")) {
                return "$projectDirectory/$name";
            }
        }
        return null;
    }

    private function writeDefaults(string $stage, string $srcDirectory, ?string $userConfig): void
    {
        $lines = ['parameters:'];
        $level = trim($this->defaultLevel);
        $lines[] = "\tlevel: " . (ctype_digit($level) || $level === 'max' ? $level : self::neonString($level));
        $lines[] = "\tphpVersion: " . PHP_VERSION_ID;
        if (!$this->declaresPaths($userConfig) && is_dir($srcDirectory)) {
            $lines[] = "\tpaths:";
            $lines[] = "\t\t- " . self::neonString($srcDirectory);
        }
        file_put_contents("$stage/defaults.neon", implode("\n", $lines) . "\n");
    }

    /**
     * @param list<string> $pmmpDirs
     * @param list<string> $scanDirectories
     * @param list<string> $extraBootstrapFiles
     */
    private function writeConfig(
        string $stage,
        ?string $userConfig,
        array $pmmpDirs,
        ?string $vendorAutoload,
        array $scanDirectories,
        array $extraBootstrapFiles = []
    ): void {
        $lines = [
            'includes:',
            "\t- " . self::neonString("$stage/defaults.neon"),
        ];
        if ($userConfig !== null) {
            $lines[] = "\t- " . self::neonString($userConfig);
        }

        $lines[] = 'parameters:';
        $lines[] = "\ttmpDir: " . self::neonString("$stage/cache");

        // Scan PocketMine-MP and Composer vendor/ statically instead of running vendor/autoload.php,
        // which would otherwise execute plugin classes at runtime when checking child signatures.
        $scans = [...$pmmpDirs, ...$scanDirectories];
        if ($vendorAutoload !== null && is_file($vendorAutoload)) {
            $scans[] = dirname($vendorAutoload);
        }
        $bootstrap = [];
        foreach ($extraBootstrapFiles as $file) {
            if (!is_file($file)) {
                continue;
            }
            if (str_ends_with(str_replace('\\', '/', $file), '/vendor/autoload.php')) {
                $scans[] = dirname($file);
            } else {
                $bootstrap[] = $file;
            }
        }
        $bootstrap = array_values(array_unique($bootstrap));
        if ($bootstrap !== []) {
            $lines[] = "\tbootstrapFiles:";
            foreach ($bootstrap as $file) {
                $lines[] = "\t\t- " . self::neonString($file);
            }
        }

        $scans = array_values(array_unique(array_filter($scans, 'is_dir')));
        if ($scans !== []) {
            $lines[] = "\tscanDirectories:";
            foreach ($scans as $directory) {
                $lines[] = "\t\t- " . self::neonString($directory);
            }
        }

        $stubs = $this->stubs();
        if ($stubs !== []) {
            // Stubs go into both scanFiles (discovery without C extensions) and stubFiles (PHPDoc overrides).
            $lines[] = "\tscanFiles:";
            foreach ($stubs as $stub) {
                $lines[] = "\t\t- " . self::neonString($stub);
            }
            $lines[] = "\tstubFiles:";
            foreach ($stubs as $stub) {
                $lines[] = "\t\t- " . self::neonString($stub);
            }
        }

        file_put_contents("$stage/phpstan.neon", implode("\n", $lines) . "\n");
    }

    /** @return list<string> */
    private function stubs(): array
    {
        $directory = $this->stubsDirectory ?? dirname(__DIR__, 4) . '/stubs';
        $files = glob(rtrim($directory, '/') . '/*.stub') ?: [];
        sort($files);
        return array_values($files);
    }

    /** @param array<string, true> $visited */
    private function declaresPaths(?string $config, array &$visited = []): bool
    {
        if ($config === null || isset($visited[$config]) || !is_file($config)) {
            return false;
        }
        $visited[$config] = true;
        $contents = (string) file_get_contents($config);
        if (self::hasTopLevelParameter($contents, 'paths')) {
            return true;
        }
        foreach (self::includedConfigPaths($contents, dirname($config)) as $included) {
            if ($this->declaresPaths($included, $visited)) {
                return true;
            }
        }
        return false;
    }

    private static function hasTopLevelParameter(string $contents, string $name): bool
    {
        $inParameters = false;
        $paramIndent = null;
        $quotedName = preg_quote($name, '/');

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            if (preg_match('/^([ \t]*)(.*)$/', $line, $match) !== 1) {
                continue;
            }
            $indent = $match[1];
            $body = $match[2];

            if ($indent === '') {
                $inParameters = false;
                $paramIndent = null;
                if (preg_match('/^parameters\s*:(.*)$/', $body, $pm) === 1) {
                    $rest = trim($pm[1]);
                    if ($rest !== '' && !str_starts_with($rest, '#')) {
                        if (preg_match('/(?<![\w-])' . $quotedName . '!?\s*:/', $rest) === 1) {
                            return true;
                        }
                    } else {
                        $inParameters = true;
                    }
                }
                continue;
            }

            if (!$inParameters) {
                continue;
            }

            if ($paramIndent === null) {
                $paramIndent = $indent;
            }

            if ($indent === $paramIndent && preg_match('/^' . $quotedName . '!?\s*:/', $body) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function includedConfigPaths(string $contents, string $baseDir): array
    {
        $paths = [];
        $inIncludes = false;

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            if (preg_match('/^([ \t]*)(.*)$/', $line, $match) !== 1) {
                continue;
            }
            $indent = $match[1];
            $body = $match[2];

            if ($indent === '') {
                $inIncludes = false;
                if (preg_match('/^includes\s*:(.*)$/', $body, $im) === 1) {
                    $rest = trim($im[1]);
                    if (preg_match('/^\[(.*)\](?:\s*#.*)?$/', $rest, $inline) === 1) {
                        foreach (explode(',', $inline[1]) as $item) {
                            $included = trim($item, " \t\"'");
                            if ($included !== '') {
                                $paths[] = str_starts_with($included, '/') ? $included : $baseDir . '/' . $included;
                            }
                        }
                    } elseif ($rest === '' || str_starts_with($rest, '#')) {
                        $inIncludes = true;
                    }
                }
                continue;
            }

            if (!$inIncludes) {
                continue;
            }

            // A quoted entry may contain spaces; an unquoted one ends at whitespace or a comment.
            if (preg_match('/^-\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s#]+))/', $body, $item) === 1) {
                $included = $item[1] !== '' ? $item[1] : (($item[2] ?? '') !== '' ? $item[2] : ($item[3] ?? ''));
                if ($included !== '') {
                    $paths[] = str_starts_with($included, '/') ? $included : $baseDir . '/' . $included;
                }
            }
        }

        return $paths;
    }

    /** @return array{stdout: string, stderr: string, exit: int} */
    private function run(string $cwd, string $configFile): array
    {
        $binary = $this->binary ?? (is_file(dirname(__DIR__, 4) . '/vendor/bin/phpstan') ? dirname(__DIR__, 4) . '/vendor/bin/phpstan' : 'phpstan');
        $command = is_file($binary) ? [PHP_BINARY, '-d', 'opcache.enable_cli=0', $binary] : [$binary];
        $command = [...$command, 'analyse', '--no-progress', '--no-interaction', '--error-format=json', '--memory-limit=1G', '-c', $configFile];

        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, self::sanitizedEnv());
        if (!is_resource($process)) {
            throw new BuildException('Failed to start PHPStan process');
        }
        $stdout = '';
        $stderr = '';
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $openPipes = [1 => $pipes[1], 2 => $pipes[2]];
        $deadline = $this->timeoutSeconds > 0 ? microtime(true) + $this->timeoutSeconds : null;
        $exit = null;

        while ($openPipes !== [] || $exit === null) {
            if ($openPipes !== []) {
                $wait = 0.2;
                if ($deadline !== null) {
                    $remaining = $deadline - microtime(true);
                    $wait = $remaining <= 0 ? 0.0 : min($wait, $remaining);
                }
                $sec = (int) floor($wait);
                $usec = (int) (($wait - $sec) * 1_000_000);
                $read = $openPipes;
                $write = null;
                $except = null;
                if (@stream_select($read, $write, $except, $sec, $usec) > 0) {
                    foreach ($read as $pipe) {
                        $chunk = fread($pipe, 65536);
                        if ($chunk !== false && $chunk !== '') {
                            if ($pipe === $pipes[1]) {
                                $stdout .= $chunk;
                            } else {
                                $stderr .= $chunk;
                            }
                        }
                        if (feof($pipe)) {
                            $key = array_search($pipe, $openPipes, true);
                            if ($key !== false) {
                                unset($openPipes[$key]);
                            }
                            fclose($pipe);
                        }
                    }
                }
            } else {
                usleep(50_000);
            }

            if ($exit === null) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exit = $status['exitcode'];
                    foreach ($openPipes as $key => $pipe) {
                        stream_set_blocking($pipe, true);
                        $rest = (string) stream_get_contents($pipe);
                        if ($key === 1) {
                            $stdout .= $rest;
                        } else {
                            $stderr .= $rest;
                        }
                        fclose($pipe);
                        unset($openPipes[$key]);
                    }
                    break;
                }
            }

            if ($deadline !== null && microtime(true) >= $deadline) {
                proc_terminate($process, 15);
                $killAt = microtime(true) + 0.5;
                while (microtime(true) < $killAt) {
                    $status = proc_get_status($process);
                    if (!$status['running']) {
                        break;
                    }
                    usleep(50_000);
                }
                if (proc_get_status($process)['running']) {
                    proc_terminate($process, 9);
                }
                foreach ($openPipes as $pipe) {
                    fclose($pipe);
                }
                proc_close($process);
                throw new BuildException("PHPStan timed out after {$this->timeoutSeconds} second(s)");
            }
        }

        foreach ($openPipes as $pipe) {
            fclose($pipe);
        }
        $closed = proc_close($process);

        return ['stdout' => $stdout, 'stderr' => $stderr, 'exit' => $exit ?? $closed];
    }

    private function report(string $stdout, string $stderr, int $exit): int
    {
        $data = json_decode($stdout, true);
        if (!is_array($data) || !isset($data['totals'])) {
            $detail = trim($stderr !== '' ? $stderr : $stdout);
            throw new BuildException('PHPStan failed' . ($detail !== '' ? ": $detail" : ''));
        }

        foreach ((array) ($data['errors'] ?? []) as $error) {
            $this->emitFinding('PHPStan: ' . (string) $error);
        }
        foreach ((array) ($data['files'] ?? []) as $file => $entry) {
            $path = $this->relativePath((string) $file);
            foreach ((array) ($entry['messages'] ?? []) as $message) {
                $line = isset($message['line']) && is_int($message['line']) ? $message['line'] : null;
                $this->emitFinding('PHPStan: ' . (string) ($message['message'] ?? ''), $path, $line);
            }
        }

        $total = (int) ($data['totals']['errors'] ?? 0) + (int) ($data['totals']['file_errors'] ?? 0);
        if ($exit === 0 && $total === 0) {
            $this->reporter->info('PHPStan passed with no errors');
        } elseif ($total === 0) {
            $detail = trim($stderr !== '' ? $stderr : $stdout);
            throw new BuildException("PHPStan exited with code $exit" . ($detail !== '' ? ": $detail" : ''));
        } else {
            $this->reporter->info("PHPStan reported $total issue(s)");
        }
        return $total;
    }

    private function emitFinding(string $message, ?string $file = null, ?int $line = null): void
    {
        if ($this->failOnError) {
            $this->reporter->error($message, $file, $line, 'phpstan');
        } else {
            $this->reporter->warning($message, $file, $line, 'phpstan');
        }
    }

    private function relativePath(string $file): string
    {
        $normalized = str_replace('\\', '/', $file);
        foreach (array_filter([(string) realpath($this->root), rtrim($this->root, '/')]) as $root) {
            $prefix = rtrim(str_replace('\\', '/', $root), '/') . '/';
            if (str_starts_with($normalized, $prefix)) {
                return substr($normalized, strlen($prefix));
            }
        }
        return $file;
    }

    private static function neonString(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    /** @return list<string> */
    private function pmmpScanDirectories(string $pmmpPath): array
    {
        if (is_dir($pmmpPath)) {
            $dir = $pmmpPath;
        } else {
            $key = realpath($pmmpPath) ?: $pmmpPath;
            if (!isset($this->extractedPmmp[$key])) {
                $target = $this->workDirectory . '/pmmp-' . substr(sha1($key), 0, 12);
                if (!is_file("$target/vendor/autoload.php")) {
                    if (!is_dir($target)) {
                        mkdir($target, 0700, true);
                    }
                    try {
                        (new \Phar($pmmpPath))->extractTo($target, null, true);
                    } catch (\PharException|\UnexpectedValueException $e) {
                        throw new BuildException("Failed to extract PocketMine-MP PHAR '$pmmpPath': {$e->getMessage()}");
                    }
                    if (!is_file("$target/vendor/autoload.php")) {
                        throw new BuildException("Extracted PocketMine-MP PHAR has no vendor/autoload.php: $pmmpPath");
                    }
                }
                $this->extractedPmmp[$key] = $target;
            }
            $dir = $this->extractedPmmp[$key];
        }

        $subdirectories = array_values(array_filter(
            ["$dir/src", "$dir/vendor", "$dir/generated"],
            'is_dir'
        ));
        return $subdirectories !== [] ? $subdirectories : [$dir];
    }

    /** @return array<string, string> */
    private static function sanitizedEnv(): array
    {
        $env = getenv();
        foreach (array_keys($env) as $key) {
            if (str_starts_with($key, 'INPUT_') || in_array($key, ['GITHUB_TOKEN', 'GH_TOKEN', 'COMPOSER_AUTH'], true)) {
                unset($env[$key]);
            }
        }
        return $env;
    }
}
