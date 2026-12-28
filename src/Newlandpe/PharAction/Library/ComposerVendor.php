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
use Newlandpe\PharAction\Shading\VendorShader;
use Newlandpe\PharAction\Support\Paths;

/**
 * Installs only what the PHAR needs at runtime.
 *
 * Without a composer.lock, `composer install --no-dev` still resolves require-dev,
 * so PocketMine-MP and its extensions would block the build. The install therefore
 * runs in a throwaway copy whose composer.json has development requirements removed.
 */
final class ComposerVendor
{
    private const SERVER_PACKAGES = [
        'pocketmine/pocketmine-mp',
        'axolotl-pm/pocketmine-mp',
        'altayofficial/altay',
    ];

    public function __construct(private readonly Reporter $reporter, private readonly string $workDirectory)
    {
    }

    /** @return array<string, string> PHAR name => contents, empty when nothing is needed */
    public function install(string $project, string $namespace, ?VendorShader $shader = null): array
    {
        $stage = $this->prepare($project, $namespace);
        return $stage === null ? [] : $this->finalize($stage, $shader);
    }

    /** Installs unshaded runtime packages into a staging directory, or returns null when nothing is needed. */
    public function prepare(string $project, string $namespace): ?string
    {
        if (!is_file("$project/composer.json")) {
            return null;
        }
        $manifest = json_decode((string) file_get_contents("$project/composer.json"), false);
        if (!$manifest instanceof \stdClass) {
            throw new BuildException('composer.json is not a valid JSON object');
        }
        if (!self::hasRuntimePackages($manifest)) {
            return null;
        }

        $stage = $this->workDirectory . '/composer-' . bin2hex(random_bytes(6));
        mkdir($stage, 0700, true);
        $this->copy($project, $stage);

        $locked = is_file("$project/composer.lock");
        if (!$locked) {
            unset($manifest->{'require-dev'});
        }
        if (isset($manifest->require) && $manifest->require instanceof \stdClass) {
            foreach (self::SERVER_PACKAGES as $serverPackage) {
                unset($manifest->require->{$serverPackage});
            }
        }
        // Virions require the server package; the running server provides it.
        $manifest->replace ??= new \stdClass();
        foreach (self::SERVER_PACKAGES as $serverPackage) {
            $manifest->replace->{$serverPackage} = '*';
        }
        foreach ($manifest->repositories ?? [] as $repository) {
            if (($repository->type ?? '') !== 'path') {
                continue;
            }
            // Relative path repositories would break in the copy.
            if (!str_starts_with($repository->url, '/')) {
                $repository->url = "$project/{$repository->url}";
            }
            // Symlinked packages would point outside the staging directory.
            $repository->options ??= new \stdClass();
            $repository->options->symlink = false;
        }
        if ($locked) {
            $this->stripServerFromLock("$stage/composer.lock", $manifest);
            // Composer installs from what the lock records, not from composer.json.
            $this->stagePathPackages("$stage/composer.lock", $project);
        } else {
            $this->reporter->info('No composer.lock: resolving runtime requirements only');
        }

        // Without this, plugins with equal requirements declare the same autoloader class.
        $manifest->config ??= new \stdClass();
        $manifest->config->{'autoloader-suffix'} = md5($namespace);
        file_put_contents("$stage/composer.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // Extensions are needed by the server that runs the PHAR, not by this runner.
        $this->run([
            'composer', 'install', '--working-dir=' . $stage, '--no-dev', '--no-interaction', '--no-progress',
            '--no-scripts', '--no-plugins', '--prefer-dist', '--optimize-autoloader',
            '--ignore-platform-req=ext-*', '--ignore-platform-req=lib-*',
        ]);
        foreach (self::SERVER_PACKAGES as $serverPackage) {
            if (is_dir("$stage/vendor/$serverPackage")) {
                throw new BuildException("A runtime dependency pulls in $serverPackage; move it to require-dev");
            }
        }

        return $stage;
    }

    /** Makes locked path packages resolve from the project and be copied, not symlinked. */
    private function stagePathPackages(string $lockFile, string $project): void
    {
        $lock = json_decode((string) file_get_contents($lockFile), false);
        if (!$lock instanceof \stdClass) {
            throw new BuildException('composer.lock is not a valid JSON object');
        }
        $changed = false;
        foreach ($lock->packages ?? [] as $package) {
            if (($package->dist->type ?? '') !== 'path') {
                continue;
            }
            if (!str_starts_with($package->dist->url, '/')) {
                $package->dist->url = "$project/{$package->dist->url}";
            }
            $package->{'transport-options'} = (object) ((array) ($package->{'transport-options'} ?? []));
            $package->{'transport-options'}->symlink = false;
            $changed = true;
        }
        if ($changed) {
            file_put_contents($lockFile, json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
    }

    /** Removes the server package, and what only it needs, from the staged lock file. */
    private function stripServerFromLock(string $lockFile, \stdClass $manifest): void
    {
        $lock = json_decode((string) file_get_contents($lockFile), false);
        if (!$lock instanceof \stdClass) {
            throw new BuildException('composer.lock is not a valid JSON object');
        }
        $packages = [];
        foreach ($lock->packages ?? [] as $package) {
            $packages[$package->name] = $package;
        }
        $reach = static function (array $queue, array $stop) use ($packages): array {
            $seen = [];
            while ($queue !== []) {
                $name = (string) array_shift($queue);
                if (!isset($packages[$name]) || isset($seen[$name]) || in_array($name, $stop, true)) {
                    continue;
                }
                $seen[$name] = true;
                array_push($queue, ...array_keys((array) ($packages[$name]->require ?? [])));
            }
            return $seen;
        };
        $server = $reach(self::SERVER_PACKAGES, []);
        if ($server === []) {
            return;
        }
        $needed = $reach(array_keys((array) ($manifest->require ?? [])), self::SERVER_PACKAGES);
        $drop = array_diff_key($server, $needed);
        $lock->packages = array_values(array_filter(
            $lock->packages,
            static fn (\stdClass $package): bool => !isset($drop[$package->name])
        ));
        file_put_contents($lockFile, json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Installed packages that declare `extra.virion`, reachable from the project's
     * `require` through virions only.
     *
     * @return array<string, array{directory: string, namespace: string}> keyed by package name
     */
    public function virions(string $stage): array
    {
        $installedFile = "$stage/vendor/composer/installed.json";
        if (!is_file($installedFile)) {
            return [];
        }
        $installed = [];
        foreach (json_decode((string) file_get_contents($installedFile), false)->packages ?? [] as $package) {
            $installed[$package->name] = $package;
        }

        $manifest = json_decode((string) file_get_contents("$stage/composer.json"), false);
        $queue = array_keys((array) ($manifest->require ?? []));
        $virions = [];
        while ($queue !== []) {
            $name = (string) array_shift($queue);
            $package = $installed[$name] ?? null;
            if ($package === null || isset($virions[$name]) || !isset($package->extra->virion)) {
                continue;
            }
            $namespace = trim((string) ($package->extra->virion->{'namespace-root'} ?? ''), '\\');
            if ($namespace === '') {
                throw new BuildException("Virion $name has no extra.virion.namespace-root");
            }
            // Shaded code has no autoloader to include these, and vendor/ would point at removed files.
            if (!empty($package->autoload->files)) {
                throw new BuildException("Virion $name declares autoload.files, which is not supported");
            }
            $virions[$name] = [
                'directory' => "$stage/vendor/composer/{$package->{'install-path'}}",
                'namespace' => $namespace,
            ];
            array_push($queue, ...array_keys((array) ($package->require ?? [])));
        }
        return $virions;
    }

    /**
     * Applies optional vendor shading and collects the bundled vendor/ files.
     *
     * @return array<string, string> PHAR name => contents
     */
    public function finalize(string $stage, ?VendorShader $shader = null): array
    {
        if ($shader?->shadeVendor($stage)) {
            $this->run([
                'composer', 'dump-autoload', '--working-dir=' . $stage, '--no-dev', '--no-scripts', '--no-plugins',
                '--optimize', '--ignore-platform-req=ext-*', '--ignore-platform-req=lib-*',
            ]);
            $shader->renameFileIdentifiers($stage);
        }

        $files = [];
        foreach (Paths::files("$stage/vendor", $this->workDirectory) as $name => $path) {
            if (preg_match('~(^|/)\.git[^/]*(/|$)~', $name) !== 1 || str_starts_with($name, 'composer/')) {
                $files["vendor/$name"] = (string) file_get_contents($path);
            }
        }
        $this->reporter->info('Bundling ' . count($files) . ' files from vendor/');
        return $files;
    }

    private static function hasRuntimePackages(\stdClass $manifest): bool
    {
        foreach (array_keys((array) ($manifest->require ?? [])) as $package) {
            if (str_contains((string) $package, '/') && !in_array((string) $package, self::SERVER_PACKAGES, true)) {
                return true;
            }
        }
        return false;
    }

    private function copy(string $from, string $to): void
    {
        // `build` and `dist` usually hold earlier output of this very action.
        $skip = ['.git', 'vendor', 'build', 'dist'];
        $filter = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $file): bool => !$file->isLink()
                && !in_array(substr($file->getPathname(), strlen($from) + 1), $skip, true)
        );
        foreach (new \RecursiveIteratorIterator($filter, \RecursiveIteratorIterator::SELF_FIRST) as $path => $file) {
            $target = $to . substr($path, strlen($from));
            $file->isDir() ? mkdir($target) : copy($path, $target);
        }
    }

    /** @return array<string, string> */
    public static function sanitizedEnv(): array
    {
        $env = getenv();
        foreach (['INPUT_TOKEN', 'GITHUB_TOKEN', 'GH_TOKEN'] as $secret) {
            unset($env[$secret]);
        }
        $env['COMPOSER_ALLOW_SUPERUSER'] = '1';
        return $env;
    }

    /** @param list<string> $command */
    private function run(array $command): void
    {
        $process = proc_open($command, [1 => STDOUT, 2 => STDOUT], $pipes, null, self::sanitizedEnv());
        if (proc_close($process) !== 0) {
            throw new BuildException("composer {$command[1]} failed; see the log above");
        }
    }
}
