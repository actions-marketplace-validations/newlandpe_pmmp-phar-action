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

namespace ChernegaSergiy\PharAction\Shading;

use ChernegaSergiy\PharAction\BuildException;
use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Support\Paths;

/** Moves installed Composer packages under the plugin's namespace. */
final class VendorShader
{
    /** Packages whose classes an extension defines itself, so renaming the PHP copy would bypass it. */
    private const PROVIDED_BY_EXTENSION = ['google/protobuf' => 'protobuf'];

    private readonly SymbolTable $table;
    private ?SymbolShader $shader = null;
    /** @var list<string> */
    private array $fileIdentifiers = [];

    /** @param true|list<string> $packages `true` selects every runtime package */
    public function __construct(
        private readonly string $prefix,
        private readonly bool|array $packages,
        private readonly Reporter $reporter
    ) {
        $this->table = new SymbolTable();
    }

    /**
     * Shades an installed vendor directory in place.
     *
     * @return bool whether anything was shaded, so the autoloader must be dumped again
     */
    public function shadeVendor(string $stage): bool
    {
        $installedFile = "$stage/vendor/composer/installed.json";
        $installed = json_decode((string) file_get_contents($installedFile), false, 512, JSON_THROW_ON_ERROR);
        $extensions = self::extensions($stage, $installed->packages);
        $selected = $this->select($installed->packages, $extensions);
        if ($selected === []) {
            return false;
        }

        foreach ($selected as $package) {
            $directory = "$stage/vendor/composer/{$package->{'install-path'}}";
            foreach (self::phpFiles($directory, $stage) as $path) {
                try {
                    PhpSymbols::collect((string) file_get_contents($path), $this->table);
                } catch (\PhpParser\Error $e) {
                    $this->reporter->warning("Not shading unparsable file of {$package->name}: " . basename($path));
                }
            }
        }
        $this->shader = new SymbolShader($this->table, $this->prefix, $extensions);

        $directories = array_map(
            static fn (object $package): string => (string) realpath("$stage/vendor/composer/{$package->{'install-path'}}"),
            $selected
        );
        foreach (self::phpFiles("$stage/vendor", $stage) as $name => $path) {
            if (str_starts_with($name, 'composer/')) {
                continue;
            }
            $real = (string) realpath($path);
            $moved = array_filter($directories, static fn (string $d): bool => str_starts_with($real, "$d/")) !== [];
            file_put_contents($path, $this->shadeCode((string) file_get_contents($path), $moved, $name));
        }

        foreach ($selected as $package) {
            $this->rewriteAutoload($package);
        }
        file_put_contents($installedFile, json_encode($installed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return true;
    }

    /** Points code that is not part of vendor/ at the shaded packages. */
    public function shadeCode(string $code, bool $moved = false, string $name = ''): string
    {
        if ($this->shader === null) {
            return $code;
        }
        try {
            return $this->shader->shade($code, $moved);
        } catch (\PhpParser\Error $e) {
            $this->reporter->warning("Not shading unparsable file: $name");
            return $code;
        }
    }

    /**
     * Composer loads each `files` entry once per identifier, across all plugins.
     * Shaded copies therefore need identifiers of their own.
     */
    public function renameFileIdentifiers(string $stage): void
    {
        foreach (['autoload_files.php', 'autoload_static.php'] as $file) {
            $path = "$stage/vendor/composer/$file";
            if (!is_file($path)) {
                continue;
            }
            $code = (string) file_get_contents($path);
            foreach ($this->fileIdentifiers as $identifier) {
                $code = str_replace("'$identifier'", "'" . md5($this->prefix . $identifier) . "'", $code);
            }
            file_put_contents($path, $code);
        }
    }

    /**
     * @param list<object> $installed
     * @param list<string> $extensions
     * @return list<object>
     */
    private function select(array $installed, array $extensions): array
    {
        $byName = array_column(array_map(static fn (object $p): array => [$p->name, $p], $installed), 1, 0);
        if (is_array($this->packages)) {
            $selected = [];
            foreach ($this->packages as $name) {
                if (!isset($byName[$name])) {
                    throw new BuildException("shadeVendor names '$name', which is not an installed runtime package");
                }
                if (in_array(self::PROVIDED_BY_EXTENSION[$name] ?? '', $extensions, true)) {
                    $this->reporter->warning("Shading $name replaces ext-" . self::PROVIDED_BY_EXTENSION[$name] . ' with the slower PHP implementation');
                }
                $selected[] = $byName[$name];
            }
            return $selected;
        }
        return array_values(array_filter($installed, function (object $package) use ($extensions): bool {
            $extension = self::PROVIDED_BY_EXTENSION[$package->name] ?? null;
            if ($extension !== null && in_array($extension, $extensions, true)) {
                $this->reporter->info("Not shading {$package->name}: ext-$extension provides its classes");
                return false;
            }
            return true;
        }));
    }

    /**
     * Turns PSR mappings into class maps: the directory layout no longer matches
     * the new namespaces, but a class map does not care.
     */
    private function rewriteAutoload(object $package): void
    {
        $autoload = $package->autoload ?? null;
        if ($autoload === null) {
            return;
        }
        $classmap = (array) ($autoload->classmap ?? []);
        foreach (['psr-4', 'psr-0'] as $standard) {
            foreach ((array) ($autoload->$standard ?? []) as $directories) {
                foreach ((array) $directories as $directory) {
                    $classmap[] = $directory === '' ? '.' : $directory;
                }
            }
            unset($autoload->$standard);
        }
        if ($classmap !== []) {
            $autoload->classmap = array_values(array_unique($classmap));
        }
        foreach ((array) ($autoload->files ?? []) as $file) {
            $this->fileIdentifiers[] = md5("{$package->name}:$file");
        }
    }

    /**
     * @param list<object> $installed
     * @return list<string> extensions required by the project or any package
     */
    private static function extensions(string $stage, array $installed): array
    {
        $root = json_decode((string) file_get_contents("$stage/composer.json"), false, 512, JSON_THROW_ON_ERROR);
        $names = [];
        foreach ([$root, ...$installed] as $manifest) {
            foreach (array_keys((array) ($manifest->require ?? [])) as $requirement) {
                if (str_starts_with((string) $requirement, 'ext-')) {
                    $names[strtolower(substr((string) $requirement, 4))] = true;
                }
            }
        }
        return array_keys($names);
    }

    /** @return array<string, string> */
    private static function phpFiles(string $directory, string $root): array
    {
        return array_filter(
            Paths::files($directory, $root),
            static fn (string $path): bool => str_ends_with($path, '.php')
        );
    }
}
