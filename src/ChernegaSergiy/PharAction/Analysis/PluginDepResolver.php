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
use ChernegaSergiy\PharAction\Config\ProjectConfig;
use ChernegaSergiy\PharAction\Config\Yaml;
use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Support\Git;
use ChernegaSergiy\PharAction\Support\Paths;
use ChernegaSergiy\PharAction\Support\Semver;

/** Resolves external plugin dependencies (depend/softdepend) for PHPStan analysis. */
final class PluginDepResolver
{
    private const MAX_CANDIDATES = 10;

    /** @var array<string, array{scanDirectories: list<string>, bootstrapFiles: list<string>, names: list<string>}> */
    private array $cache = [];

    /** @var array<string, array{string, string}> */
    private array $checkoutCache = [];

    public function __construct(
        private readonly Git $git,
        private readonly Reporter $reporter,
        private readonly string $root,
        private readonly string $workDirectory,
        private readonly string $token = ''
    ) {
    }

    /** @return list<string> */
    public static function parseInput(string $input): array
    {
        $entries = [];
        foreach (preg_split('/\r?\n/', $input) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '#')) {
                $entries[] = $line;
            }
        }
        return $entries;
    }

    /**
     * @param list<string|array<string, mixed>> $specs
     * @param list<string> $hostApis
     * @return array{scanDirectories: list<string>, bootstrapFiles: list<string>, names: list<string>}
     */
    public function resolve(array $specs, string $projectDirectory, array $hostApis): array
    {
        $scanDirectories = [];
        $bootstrapFiles = [];
        $names = [];
        foreach ($specs as $spec) {
            $resolved = $this->resolveOne($spec, $projectDirectory, $hostApis);
            array_push($scanDirectories, ...$resolved['scanDirectories']);
            array_push($bootstrapFiles, ...$resolved['bootstrapFiles']);
            array_push($names, ...$resolved['names']);
        }
        return [
            'scanDirectories' => array_values(array_unique($scanDirectories)),
            'bootstrapFiles' => array_values(array_unique($bootstrapFiles)),
            'names' => array_values(array_unique($names)),
        ];
    }

    /**
     * @param string|array<string, mixed> $spec
     * @param list<string> $hostApis
     * @return array{scanDirectories: list<string>, bootstrapFiles: list<string>, names: list<string>}
     */
    private function resolveOne(string|array $spec, string $projectDirectory, array $hostApis): array
    {
        $cacheKey = json_encode([$spec, $projectDirectory, $hostApis]);
        if (is_string($cacheKey) && isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        if (is_array($spec)) {
            $src = trim((string) ($spec['src'] ?? ''));
            if ($src === '') {
                throw new BuildException("Each PHPStan plugin dependency entry needs a 'src' value");
            }
            if (self::isUrl($src)) {
                $result = $this->resolveUrl($src);
            } elseif (self::looksLikeLocalPath($src, $projectDirectory, $this->root)) {
                $result = $this->resolveLocal($src, $projectDirectory);
            } else {
                [$owner, $repo, $project, $inlineRef] = self::parseGitHubSpec($src);
                $result = $this->resolveGitHub(
                    $owner,
                    $repo,
                    $project,
                    (string) ($spec['ref'] ?? $inlineRef),
                    (string) ($spec['version'] ?? '*'),
                    (string) ($spec['branch'] ?? ''),
                    $hostApis
                );
            }
        } else {
            $spec = trim($spec);
            if ($spec === '') {
                return ['scanDirectories' => [], 'bootstrapFiles' => [], 'names' => []];
            }
            if (self::isUrl($spec)) {
                $result = $this->resolveUrl($spec);
            } elseif (self::looksLikeLocalPath($spec, $projectDirectory, $this->root)) {
                $result = $this->resolveLocal($spec, $projectDirectory);
            } else {
                [$owner, $repo, $project, $ref] = self::parseGitHubSpec($spec);
                $result = $this->resolveGitHub($owner, $repo, $project, $ref, '*', '', $hostApis);
            }
        }

        if (is_string($cacheKey)) {
            $this->cache[$cacheKey] = $result;
        }
        return $result;
    }

    private static function isUrl(string $spec): bool
    {
        return preg_match('#^(https?|file)://#i', $spec) === 1;
    }

    private static function looksLikeLocalPath(string $spec, string $projectDirectory, string $root): bool
    {
        if (
            str_starts_with($spec, '/')
            || str_starts_with($spec, './')
            || str_starts_with($spec, '../')
            || str_ends_with(strtolower($spec), '.phar')
        ) {
            return true;
        }
        foreach ([$projectDirectory, $root] as $base) {
            try {
                $candidate = Paths::join($base, $spec);
                if (is_file($candidate) || is_dir($candidate)) {
                    return true;
                }
            } catch (BuildException) {
            }
        }
        return false;
    }

    /** @return array{string, string, ?string, string} */
    private static function parseGitHubSpec(string $spec): array
    {
        if (preg_match('#^([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+)(?:/([A-Za-z0-9._-]+))?(?:@([^\s]+))?$#', $spec, $m) !== 1) {
            throw new BuildException("Unsupported PHPStan plugin dependency: $spec");
        }
        $project = ($m[3] ?? '') !== '' ? $m[3] : null;
        return [$m[1], $m[2], $project, $m[4] ?? ''];
    }

    /** @return array{scanDirectories: list<string>, bootstrapFiles: list<string>, names: list<string>} */
    private function resolveLocal(string $spec, string $projectDirectory): array
    {
        $path = $this->locateLocalPath($spec, $projectDirectory);
        if (is_file($path)) {
            if (!str_ends_with(strtolower($path), '.phar')) {
                throw new BuildException("PHPStan dependency must be a .phar file or directory: $spec");
            }
            return $this->extractPhar($path);
        }

        if (is_dir("$path/src")) {
            return [
                'scanDirectories' => ["$path/src"],
                'bootstrapFiles' => is_file("$path/vendor/autoload.php") ? ["$path/vendor/autoload.php"] : [],
                'names' => $this->readPluginName($path),
            ];
        }

        $phars = glob("$path/*.phar") ?: [];
        if ($phars !== []) {
            sort($phars);
            $scanDirectories = [];
            $bootstrapFiles = [];
            $names = [];
            foreach ($phars as $phar) {
                $extracted = $this->extractPhar($phar);
                array_push($scanDirectories, ...$extracted['scanDirectories']);
                array_push($bootstrapFiles, ...$extracted['bootstrapFiles']);
                array_push($names, ...$extracted['names']);
            }
            return [
                'scanDirectories' => array_values(array_unique($scanDirectories)),
                'bootstrapFiles' => array_values(array_unique($bootstrapFiles)),
                'names' => array_values(array_unique($names)),
            ];
        }

        return [
            'scanDirectories' => [$path],
            'bootstrapFiles' => is_file("$path/vendor/autoload.php") ? ["$path/vendor/autoload.php"] : [],
            'names' => $this->readPluginName($path),
        ];
    }

    private function locateLocalPath(string $spec, string $projectDirectory): string
    {
        if (str_starts_with($spec, '/')) {
            if (!is_file($spec) && !is_dir($spec)) {
                throw new BuildException("PHPStan dependency not found: $spec");
            }
            return $spec;
        }
        foreach ([$projectDirectory, $this->root] as $base) {
            $candidate = Paths::join($base, $spec);
            if (is_file($candidate) || is_dir($candidate)) {
                return $candidate;
            }
        }
        throw new BuildException("PHPStan dependency not found: $spec");
    }

    /** @return array{scanDirectories: list<string>, bootstrapFiles: list<string>, names: list<string>} */
    private function resolveUrl(string $url): array
    {
        if (!is_dir($this->workDirectory)) {
            mkdir($this->workDirectory, 0700, true);
        }
        $tmp = $this->workDirectory . '/dep-' . bin2hex(random_bytes(6)) . '.phar';
        $command = ['curl', '-fsSL', '-o', $tmp];
        $useStdin = $this->token !== '' && str_starts_with($url, 'https://github.com/');
        if ($useStdin) {
            $command[] = '-K';
            $command[] = '-';
        }
        $command[] = '--';
        $command[] = $url;

        $descriptors = [
            0 => $useStdin ? ['pipe', 'r'] : ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new BuildException("Failed to download PHPStan dependency: $url");
        }
        if ($useStdin) {
            fwrite($pipes[0], "header = \"Authorization: Bearer {$this->token}\"\n");
            fclose($pipes[0]);
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        if ($exit !== 0 || !is_file($tmp) || filesize($tmp) === 0) {
            @unlink($tmp);
            throw new BuildException("Could not download PHPStan dependency: $url");
        }
        return $this->extractPhar($tmp);
    }

    /** @return array{scanDirectories: list<string>, bootstrapFiles: list<string>, names: list<string>} */
    private function extractPhar(string $pharPath): array
    {
        try {
            $phar = new \Phar($pharPath);
        } catch (\UnexpectedValueException|\PharException $e) {
            throw new BuildException("Invalid PHAR dependency '$pharPath': {$e->getMessage()}");
        }

        $target = $this->workDirectory . '/plugin-dep-' . bin2hex(random_bytes(6));
        mkdir($target, 0700, true);
        $prefix = 'phar://' . str_replace('\\', '/', $phar->getPath()) . '/';

        $iterator = new \RecursiveIteratorIterator($phar, \RecursiveIteratorIterator::LEAVES_ONLY);
        foreach ($iterator as $fileInfo) {
            if (!$fileInfo instanceof \SplFileInfo || $fileInfo->isDir()) {
                continue;
            }
            $pathname = str_replace('\\', '/', $fileInfo->getPathname());
            if (!str_starts_with($pathname, $prefix)) {
                continue;
            }
            $relative = Paths::normalize(substr($pathname, strlen($prefix)));
            if (
                $relative !== 'plugin.yml'
                && !str_starts_with($relative, 'src/')
                && !str_starts_with($relative, 'vendor/')
            ) {
                continue;
            }
            $destination = "$target/$relative";
            if (!is_dir(dirname($destination))) {
                mkdir(dirname($destination), 0700, true);
            }
            copy($pathname, $destination);
        }

        return [
            'scanDirectories' => is_dir("$target/src") ? ["$target/src"] : [],
            'bootstrapFiles' => is_file("$target/vendor/autoload.php") ? ["$target/vendor/autoload.php"] : [],
            'names' => $this->readPluginName($target),
        ];
    }

    /**
     * @param list<string> $hostApis
     * @return array{scanDirectories: list<string>, bootstrapFiles: list<string>, names: list<string>}
     */
    private function resolveGitHub(
        string $owner,
        string $repo,
        ?string $project,
        string $ref,
        string $constraint,
        string $branch,
        array $hostApis
    ): array {
        $url = $this->git->url($owner, $repo);
        $pinned = $ref !== '' ? $ref : (in_array($branch, ['', '*', '%', ':default'], true) ? '' : $branch);
        $candidates = $pinned !== '' ? [$pinned] : $this->candidates($url, $constraint);

        foreach ($candidates as $candidate) {
            $checkoutKey = "$url\0$candidate";
            if (isset($this->checkoutCache[$checkoutKey])) {
                [$directory, $sha] = $this->checkoutCache[$checkoutKey];
            } else {
                $directory = $this->workDirectory . '/plugin-git-' . bin2hex(random_bytes(6));
                try {
                    $sha = $this->git->checkout($url, $candidate, $directory);
                } catch (BuildException) {
                    if ($pinned !== '') {
                        throw new BuildException("Could not check out PHPStan plugin dependency $owner/$repo@$candidate");
                    }
                    continue;
                }
                $this->checkoutCache[$checkoutKey] = [$directory, $sha];
            }
            $pluginDir = $this->findPluginDirectory($directory, $project);
            if ($pluginDir === null) {
                continue;
            }
            if ($pinned === '' && !$this->pluginSupportsApis($pluginDir, $hostApis)) {
                continue;
            }
            $names = $this->readPluginName($pluginDir);
            $label = $names[0] ?? "$owner/$repo";
            $this->reporter->info("Using plugin dependency $label from $owner/$repo ($candidate)");
            if ($pinned === '' && $candidate === 'HEAD') {
                $this->reporter->info("Note: no tag of $owner/$repo matched '$constraint'; using default branch at $sha");
            }
            return [
                'scanDirectories' => is_dir("$pluginDir/src") ? ["$pluginDir/src"] : [],
                'bootstrapFiles' => is_file("$pluginDir/vendor/autoload.php") ? ["$pluginDir/vendor/autoload.php"] : [],
                'names' => $names,
            ];
        }

        throw new BuildException("Could not resolve PHPStan plugin dependency $owner/$repo");
    }

    /** @return list<string> */
    private function candidates(string $url, string $constraint): array
    {
        $allowPrerelease = str_contains($constraint, '-');
        $tags = array_values(array_filter(
            $this->git->tags($url),
            static fn (string $tag): bool => Semver::isVersion($tag)
                && ($allowPrerelease || !str_contains($tag, '-'))
                && Semver::satisfies($tag, $constraint)
        ));
        usort($tags, static fn (string $a, string $b): int => Semver::compare($b, $a));
        $refs = array_map(static fn (string $tag): string => "refs/tags/$tag", array_slice($tags, 0, self::MAX_CANDIDATES));
        $refs[] = 'HEAD';
        return $refs;
    }

    private function findPluginDirectory(string $checkout, ?string $project): ?string
    {
        try {
            $configs = ProjectConfig::load($checkout);
        } catch (BuildException) {
            $configs = [];
        }
        foreach ($configs as $config) {
            if ($config->isLibrary()) {
                continue;
            }
            $candidate = Paths::join($checkout, $config->path);
            if ($project !== null && strcasecmp($config->name, $project) !== 0) {
                continue;
            }
            if (is_file("$candidate/plugin.yml")) {
                return $candidate;
            }
        }
        if ($project !== null) {
            $candidate = Paths::join($checkout, $project);
            if (is_file("$candidate/plugin.yml")) {
                return $candidate;
            }
        }
        return is_file("$checkout/plugin.yml") ? $checkout : null;
    }

    /** @param list<string> $hostApis */
    private function pluginSupportsApis(string $pluginDir, array $hostApis): bool
    {
        if ($hostApis === [] || !is_file("$pluginDir/plugin.yml")) {
            return true;
        }
        $data = Yaml::file("$pluginDir/plugin.yml");
        if (!isset($data['api'])) {
            return true;
        }
        $depApis = array_values(array_map('strval', (array) $data['api']));
        foreach ($hostApis as $hostApi) {
            foreach ($depApis as $depApi) {
                if (Semver::satisfies($hostApi, "^$depApi")) {
                    continue 2;
                }
            }
            return false;
        }
        return true;
    }

    /** @return list<string> */
    private function readPluginName(string $directory): array
    {
        if (!is_file("$directory/plugin.yml")) {
            return [];
        }
        $data = Yaml::file("$directory/plugin.yml");
        $name = trim((string) ($data['name'] ?? ''));
        return $name !== '' ? [$name] : [];
    }
}
