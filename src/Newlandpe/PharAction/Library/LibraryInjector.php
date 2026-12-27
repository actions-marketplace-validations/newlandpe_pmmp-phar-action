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

namespace Newlandpe\PharAction\Library;

use Newlandpe\PharAction\BuildException;
use Newlandpe\PharAction\Reporting\Reporter;
use Newlandpe\PharAction\Shading\Shader;
use Newlandpe\PharAction\Support\Paths;

/** Adds the `libs` of a project to its files, shaded under the project's namespace. */
final class LibraryInjector
{
    /** @var list<array{name: string, version: string, antigen: string, antibody: string, origin: string}> */
    private array $injected = [];

    /** @var list<string> */
    private array $sourceDirectories = [];

    public function __construct(
        private readonly VirionResolver $resolver,
        private readonly Reporter $reporter,
        private readonly string $commit = ''
    ) {
    }

    /**
     * @param array<string, string> $files        PHAR name => contents
     * @param array<mixed>          $libs
     * @param list<string>          $pluginApis
     * @param string                $namespace    prefix of the host, with trailing backslash
     * @param string                $sourcePrefix namespace omitted from paths under src/
     * @param list<string>          $parents      virions being built, to detect cycles
     */
    public function inject(
        array &$files,
        array $libs,
        array $pluginApis,
        string $namespace,
        string $sourcePrefix,
        string $owner,
        string $repo,
        array $parents = []
    ): void {
        $shades = [];
        $seen = [];
        foreach ($libs as $lib) {
            $lib = (array) $lib;
            if (($lib['format'] ?? 'virion') !== 'virion') {
                throw new BuildException("Unsupported lib format '{$lib['format']}'; declare Composer packages in composer.json");
            }
            if (($lib['vendor'] ?? 'poggit-project') === 'raw') {
                throw new BuildException("'vendor: raw' is not supported (Poggit had it disabled); point 'src' at owner/repo/project");
            }
            $virion = $this->resolver->resolve($lib, $pluginApis, $owner, $repo);
            if (isset($seen[$virion->antigen])) {
                $this->reporter->warning("Virion {$virion->antigen} is declared twice; keeping the first");
                continue;
            }
            $seen[$virion->antigen] = true;
            $virionSource = "{$virion->directory}/src";
            if (is_dir($virionSource) && !in_array($virionSource, $this->sourceDirectories, true)) {
                $this->sourceDirectories[] = $virionSource;
            }
            $antibody = $namespace . $this->epitope((string) ($lib['epitope'] ?? 'libs')) . $virion->antigen;
            $mode = strtolower((string) ($lib['shade'] ?? Shader::SYNTAX));
            if (!in_array($mode, [Shader::SYNTAX, Shader::SINGLE, Shader::DOUBLE], true)) {
                throw new BuildException("Unknown shade mode '$mode'");
            }

            $this->add($files, $this->bundle($virion, $pluginApis, $owner, $repo, $parents), $virion, $antibody, $sourcePrefix);
            $shades[$virion->antigen] = [$antibody, $mode];
            if ($parents === []) {
                $this->injected[] = [
                    'name' => $virion->name,
                    'version' => $virion->version,
                    'antigen' => $virion->antigen,
                    'antibody' => $antibody,
                    'origin' => $virion->origin,
                ];
            }
        }

        // Shade after everything is added, so the order of `libs` does not matter.
        uksort($shades, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($files as $name => $contents) {
            if (str_ends_with($name, '.php')) {
                foreach ($shades as $antigen => [$antibody, $mode]) {
                    $contents = Shader::shade($contents, $antigen, $antibody, $mode);
                }
                $files[$name] = $contents;
            }
        }
    }

    /**
     * Adds Composer virions to the plugin's src/, shaded under its namespace.
     *
     * @param array<string, string>                                   $files   PHAR name => contents
     * @param array<string, array{directory: string, namespace: string}> $virions see ComposerVendor::virions()
     */
    public function injectComposer(array &$files, array $virions, string $namespace, string $sourcePrefix): void
    {
        $shades = [];
        foreach ($virions as $package => ['directory' => $directory, 'namespace' => $antigen]) {
            $antibody = $namespace . $this->epitope('libs') . $antigen;
            $shades[$antigen] = $antibody;

            $manifest = json_decode((string) file_get_contents("$directory/composer.json"), true);
            $autoload = $manifest['autoload'] ?? [];
            $paths = array_merge((array) ($autoload['classmap'] ?? []), ...array_map(
                static fn ($path): array => (array) $path,
                array_values($autoload['psr-4'] ?? [])
            ));
            $sources = [];
            foreach (array_unique($paths) as $path) {
                $root = rtrim("$directory/$path", '/');
                // Paths::files() checks containment for directories only.
                if (is_file($root) && !str_starts_with((string) realpath($root), realpath($directory) . '/')) {
                    throw new BuildException("$package: autoload path $path points outside the package");
                }
                foreach ((is_file($root) ? [$root] : array_values(Paths::files($root, $directory))) as $file) {
                    if (str_ends_with($file, '.php')) {
                        $sources[$file] = (string) file_get_contents($file);
                    }
                }
            }
            foreach ($sources as $file => $contents) {
                // The namespace decides the target, which covers both PSR-4 and classmap layouts.
                if (
                    preg_match('/^\s*namespace\s+([\w\\\\]+)\s*[;{]/m', $contents, $match) !== 1
                    || ($match[1] !== $antigen && !str_starts_with($match[1], "$antigen\\"))
                ) {
                    $this->reporter->warning("$package: " . basename($file) . ' is outside the namespace root and is skipped');
                    continue;
                }
                $target = $antibody . substr($match[1], strlen($antigen));
                if ($sourcePrefix !== '' && str_starts_with($target, "$sourcePrefix\\")) {
                    $target = substr($target, strlen($sourcePrefix) + 1);
                }
                $name = 'src/' . str_replace('\\', '/', $target) . '/' . basename($file);
                if (isset($files[$name])) {
                    throw new BuildException("Virion $package would overwrite $name");
                }
                $files[$name] = $contents;
            }
            $this->injected[] = [
                'name' => $package,
                'version' => (string) ($manifest['version'] ?? 'composer'),
                'antigen' => $antigen,
                'antibody' => $antibody,
                'origin' => 'composer',
            ];
        }

        uksort($shades, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($files as $name => $contents) {
            if (str_ends_with($name, '.php')) {
                foreach ($shades as $antigen => $antibody) {
                    $contents = Shader::shade($contents, $antigen, $antibody);
                }
                $files[$name] = $contents;
            }
        }
    }

    /** @return list<array{name: string, version: string, antigen: string, antibody: string, origin: string}> */
    public function injected(): array
    {
        return $this->injected;
    }

    /** @return list<string> unshaded virion src/ directories on disk */
    public function sourceDirectories(): array
    {
        return $this->sourceDirectories;
    }

    /** @return array<string, string> the virion's own files, including its nested libs */
    private function bundle(Virion $virion, array $pluginApis, string $owner, string $repo, array $parents): array
    {
        if (in_array($virion->antigen, $parents, true)) {
            throw new BuildException("Circular virion dependency at {$virion->antigen}");
        }
        $files = [];
        foreach (['src', 'resources'] as $directory) {
            foreach (Paths::files("{$virion->directory}/$directory", $virion->directory) as $name => $path) {
                $files["$directory/$name"] = (string) file_get_contents($path);
            }
        }
        $libs = (array) ($virion->options['libs'] ?? []);
        if ($libs !== []) {
            [$originOwner, $originRepo] = array_pad(explode('/', explode('@', $virion->origin)[0], 2), 2, '');
            $this->inject($files, $libs, $pluginApis, $virion->antigen . '\\', '', $originOwner ?: $owner, $originRepo ?: $repo, [...$parents, $virion->antigen]);
        }
        return $files;
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $bundle
     */
    private function add(array &$files, array $bundle, Virion $virion, string $antibody, string $sourcePrefix): void
    {
        $restriction = 'src/' . str_replace('\\', '/', $virion->antigen) . '/';
        if ($sourcePrefix !== '' && str_starts_with($antibody, "$sourcePrefix\\")) {
            $antibody = substr($antibody, strlen($sourcePrefix) + 1);
        }
        $target = 'src/' . str_replace('\\', '/', $antibody) . '/';
        foreach ($bundle as $name => $contents) {
            if (str_starts_with($name, $restriction)) {
                $name = $target . substr($name, strlen($restriction));
            } elseif (str_starts_with($name, 'src/')) {
                $this->reporter->warning("{$virion->name}: $name is outside the antigen namespace and is not relocated");
            }
            if (isset($files[$name])) {
                throw new BuildException("Virion {$virion->name} would overwrite $name");
            }
            $files[$name] = $contents;
        }
    }

    private function epitope(string $epitope): string
    {
        $epitope = match ($epitope) {
            '.none' => '',
            '.sha' => 'commit_' . substr($this->commit !== '' ? $this->commit : '0000000', 0, 7),
            '.random' => '_' . bin2hex(random_bytes(4)),
            default => trim($epitope, '\\'),
        };
        if ($epitope !== '' && preg_match('/^[A-Za-z_]\w*(\\\\[A-Za-z_]\w*)*$/', $epitope) !== 1) {
            throw new BuildException("Invalid epitope: $epitope");
        }
        return $epitope === '' ? '' : "$epitope\\";
    }
}
