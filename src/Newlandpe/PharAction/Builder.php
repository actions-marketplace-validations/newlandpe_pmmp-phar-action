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

namespace Newlandpe\PharAction;

use Newlandpe\PharAction\Analysis\Linter;
use Newlandpe\PharAction\Analysis\PhpStan;
use Newlandpe\PharAction\Analysis\PluginDepResolver;
use Newlandpe\PharAction\Config\PluginManifest;
use Newlandpe\PharAction\Config\ProjectConfig;
use Newlandpe\PharAction\Config\Yaml;
use Newlandpe\PharAction\Library\ComposerVendor;
use Newlandpe\PharAction\Library\LibraryInjector;
use Newlandpe\PharAction\Library\Virion;
use Newlandpe\PharAction\Library\VirionResolver;
use Newlandpe\PharAction\Phar\PharWriter;
use Newlandpe\PharAction\Phar\SourceCollector;
use Newlandpe\PharAction\Reporting\Reporter;
use Newlandpe\PharAction\Shading\VendorShader;
use Newlandpe\PharAction\Support\Git;
use Newlandpe\PharAction\Support\Paths;

final class Builder
{
    public const VERSION = '1.5.0';

    /**
     * @param list<string|array<string, mixed>> $extraDeps
     * @param list<ProjectConfig>               $workspaceProjects
     */
    public function __construct(
        private readonly string $root,
        private readonly string $outputDirectory,
        private readonly string $workDirectory,
        private readonly Reporter $reporter,
        private readonly Git $git,
        private readonly string $commit = '',
        private readonly string $owner = '',
        private readonly string $repo = '',
        private readonly ?PhpStan $phpstan = null,
        private readonly ?PluginDepResolver $pluginDeps = null,
        private readonly array $extraDeps = [],
        private readonly array $workspaceProjects = []
    ) {
    }

    /** @return array<string, mixed> */
    public function build(ProjectConfig $project): array
    {
        return $project->isLibrary() ? $this->virion($project) : $this->plugin($project);
    }

    /** @return array<string, mixed> */
    private function plugin(ProjectConfig $project): array
    {
        $findingOffset = count($this->reporter->findings());
        $directory = Paths::join($this->root, $project->path);
        $yaml = SourceCollector::read($this->root, "{$project->path}/plugin.yml");
        $manifest = PluginManifest::parse($yaml, $this->reporter);

        $sources = SourceCollector::collect($this->root, $project);
        if (!isset($sources[$manifest->classFile($manifest->main)])) {
            throw new BuildException("Main class file not found: {$manifest->classFile($manifest->main)}");
        }
        $files = ['plugin.yml' => $yaml] + $this->lint($project, $sources, $manifest->sourcePrefix === '');

        $injector = $this->injector();
        $injector->inject(
            $files,
            (array) ($project->options['libs'] ?? []),
            $manifest->apis,
            $manifest->namespacePrefix(),
            $manifest->sourcePrefix,
            $this->owner,
            $this->repo
        );
        $shader = $this->vendorShader($project, $manifest->namespacePrefix());
        $composer = new ComposerVendor($this->reporter, $this->workDirectory);
        $stage = $composer->prepare($directory, $manifest->namespacePrefix());
        $virions = $stage === null ? [] : $composer->virions($stage);
        $injector->injectComposer($files, $virions, $manifest->namespacePrefix(), $manifest->sourcePrefix);
        $phpstanReport = $this->analyse(
            $project,
            $directory,
            $manifest->apis,
            $injector->sourceDirectories(),
            $stage !== null ? "$stage/vendor/autoload.php" : null,
            $manifest
        );
        $vendor = $stage === null ? [] : $composer->finalize($stage, $shader);
        // Virions already live under src/, so their vendor/ copies are not bundled.
        foreach (array_keys($virions) as $package) {
            $vendor = array_filter(
                $vendor,
                static fn (string $name): bool => !str_starts_with($name, "vendor/$package/"),
                ARRAY_FILTER_USE_KEY
            );
        }
        if ($shader !== null) {
            foreach ($files as $name => $contents) {
                if (str_ends_with($name, '.php')) {
                    $files[$name] = $shader->shadeCode($contents, false, $name);
                }
            }
        }
        $files += $vendor;

        $stub = '<?php __HALT_COMPILER();';
        if (isset($project->options['stub'])) {
            $declared = (string) $project->options['stub'];
            $absolute = str_starts_with($declared, '/');
            $name = $absolute ? 'stub.php' : Paths::normalize($declared);
            $files[$name] = SourceCollector::read($this->root, $absolute ? $declared : "{$project->path}/$declared");
            $stub = '<?php require "phar://" . __FILE__ . "/" . ' . var_export($name, true) . '; __HALT_COMPILER();';
        }

        return $this->write(
            $project,
            $manifest->name,
            $manifest->version,
            $files,
            $injector,
            $stub,
            [
                'main' => $manifest->main,
                'api' => $manifest->apis,
            ],
            $manifest->apis,
            $phpstanReport,
            $findingOffset
        );
    }

    private function vendorShader(ProjectConfig $project, string $namespace): ?VendorShader
    {
        $packages = $project->options['shadeVendor'] ?? false;
        if ($packages === false) {
            return null;
        }
        if ($packages !== true && !is_array($packages)) {
            throw new BuildException("shadeVendor must be true, false or a list of package names");
        }
        return new VendorShader("{$namespace}vendor\\", $packages, $this->reporter);
    }

    /** @return array<string, mixed> */
    private function virion(ProjectConfig $project): array
    {
        $findingOffset = count($this->reporter->findings());
        $directory = Paths::join($this->root, $project->path);
        $virion = Virion::load($directory, $project->options);

        $sources = [];
        foreach (['src', 'resources'] as $part) {
            foreach (Paths::files("$directory/$part", $this->root) as $name => $path) {
                $sources["$part/$name"] = [ltrim("{$project->path}/$part/$name", '/'), (string) file_get_contents($path)];
            }
        }
        $files = $this->lint($project, $sources, false);
        $files['virion.yml'] = SourceCollector::read($this->root, "{$project->path}/virion.yml");

        $injector = $this->injector();
        $injector->inject(
            $files,
            (array) ($project->options['libs'] ?? []),
            $virion->apis ?? [],
            $virion->antigen . '\\',
            '',
            $this->owner,
            $this->repo
        );
        $phpstanReport = $this->analyse($project, $directory, $virion->apis ?? [], $injector->sourceDirectories(), null);
        return $this->write(
            $project,
            $virion->name,
            $virion->version,
            $files,
            $injector,
            '<?php __HALT_COMPILER();',
            ['antigen' => $virion->antigen],
            $virion->apis ?? [],
            $phpstanReport,
            $findingOffset
        );
    }

    /**
     * @param array<string, array{string, string}> $sources
     * @return array<string, string>
     */
    private function lint(ProjectConfig $project, array $sources, bool $checkPsr): array
    {
        $options = $project->options['lint'] ?? true;
        $linter = $options === false ? null : new Linter($this->reporter, is_array($options) ? $options : []);
        $files = [];
        foreach ($sources as $name => [$repoPath, $contents]) {
            if (str_starts_with($name, 'src/') && str_ends_with(strtolower($name), '.php')) {
                $linter?->lint($name, $contents, $repoPath, $checkPsr);
            }
            $files[$name] = $contents;
        }
        return $files;
    }

    private function injector(): LibraryInjector
    {
        $resolver = new VirionResolver($this->git, $this->reporter, $this->workDirectory);
        return new LibraryInjector($resolver, $this->reporter, $this->commit);
    }

    private function shouldRunPhpStan(ProjectConfig $project): bool
    {
        if ($this->phpstan === null) {
            return false;
        }
        $lint = $project->options['lint'] ?? true;
        if ($lint === false) {
            return false;
        }
        return !is_array($lint) || ($lint['phpstan'] ?? true) !== false;
    }

    /**
     * @param list<string> $apis
     * @param list<string> $virionDirs
     * @return array{enabled: bool, pmmp: ?string, issues: int}
     */
    private function analyse(
        ProjectConfig $project,
        string $directory,
        array $apis,
        array $virionDirs,
        ?string $vendorAutoload,
        ?PluginManifest $manifest = null
    ): array {
        if (!$this->shouldRunPhpStan($project)) {
            return ['enabled' => false, 'pmmp' => null, 'issues' => 0];
        }
        if ($vendorAutoload === null && is_file("$directory/vendor/autoload.php")) {
            $vendorAutoload = "$directory/vendor/autoload.php";
        }

        $scanDirs = $virionDirs;
        $bootstrapFiles = [];
        $resolvedNames = [];

        $wantedDeps = $manifest?->allDepends() ?? [];
        if ($wantedDeps !== []) {
            $wantedLower = array_map('strtolower', $wantedDeps);
            foreach ($this->workspaceProjects as $sibling) {
                if ($sibling->isLibrary() || $sibling->path === $project->path) {
                    continue;
                }
                $siblingDir = Paths::join($this->root, $sibling->path);
                if (!is_file("$siblingDir/plugin.yml")) {
                    continue;
                }
                $siblingPluginName = trim((string) (Yaml::file("$siblingDir/plugin.yml")['name'] ?? ''));
                $candidates = array_filter([$siblingPluginName, $sibling->name], static fn (string $v): bool => $v !== '');
                $matched = false;
                foreach ($candidates as $candidate) {
                    if (in_array(strtolower($candidate), $wantedLower, true)) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    continue;
                }
                if (is_dir("$siblingDir/src")) {
                    $scanDirs[] = "$siblingDir/src";
                }
                if (is_file("$siblingDir/vendor/autoload.php")) {
                    $bootstrapFiles[] = "$siblingDir/vendor/autoload.php";
                }
                array_push($resolvedNames, ...$candidates);
            }
        }

        $lint = $project->options['lint'] ?? null;
        $projectDeps = is_array($lint) && isset($lint['phpstanDeps']) ? array_values((array) $lint['phpstanDeps']) : [];
        $configuredDeps = [...$this->extraDeps, ...$projectDeps];
        if ($configuredDeps !== []) {
            $resolver = $this->pluginDeps ?? new PluginDepResolver($this->git, $this->reporter, $this->root, $this->workDirectory);
            $resolved = $resolver->resolve($configuredDeps, $directory, $apis);
            array_push($scanDirs, ...$resolved['scanDirectories']);
            array_push($bootstrapFiles, ...$resolved['bootstrapFiles']);
            array_push($resolvedNames, ...$resolved['names']);
        }

        if ($wantedDeps !== []) {
            $resolvedLower = array_map('strtolower', $resolvedNames);
            foreach ($wantedDeps as $dep) {
                if (!in_array(strtolower($dep), $resolvedLower, true)) {
                    $this->reporter->info("PHPStan: plugin dependency '$dep' from plugin.yml was not provided; add it via phpstan-deps if analysis reports unknown classes");
                }
            }
        }

        $issues = $this->phpstan->analyse($directory, $apis, $scanDirs, $vendorAutoload, $bootstrapFiles);
        return [
            'enabled' => true,
            'pmmp' => $this->phpstan->lastPmmpLabel(),
            'issues' => $issues,
        ];
    }

    /**
     * @param array<string, string>                             $files
     * @param array<string, mixed>                              $extra
     * @param list<string>                                      $apis
     * @param array{enabled: bool, pmmp: ?string, issues: int}  $phpstanReport
     * @return array<string, mixed>
     */
    private function write(
        ProjectConfig $project,
        string $name,
        string $version,
        array $files,
        LibraryInjector $injector,
        string $stub,
        array $extra,
        array $apis,
        array $phpstanReport,
        int $findingOffset
    ): array {
        // Shading rewrites source, so check what is actually shipped.
        foreach ($files as $file => $contents) {
            if (str_starts_with($file, 'src/') && str_ends_with($file, '.php')) {
                try {
                    \PhpToken::tokenize($contents, TOKEN_PARSE);
                } catch (\ParseError $e) {
                    if (($project->options['lint'] ?? true) !== false) {
                        throw new BuildException("Syntax error in packaged file $file: {$e->getMessage()}");
                    }
                }
            }
        }
        $injected = $injector->injected();
        if ($injected !== []) {
            $files['virus-infections.json'] = (string) json_encode(array_column($injected, null, 'antibody'));
        }

        $path = $this->outputDirectory . '/' . preg_replace('/[^A-Za-z0-9_.-]+/', '_', $project->name) . '.phar';
        if (is_file($path . '.sha256')) {
            unlink($path . '.sha256');
        }
        $fullGzip = $project->options['fullGzip'] ?? false;
        PharWriter::write(
            $path,
            $files,
            $extra + [
                'name' => $name,
                'version' => $version,
                'builder' => 'pmmp-phar-action/' . self::VERSION,
                'buildTime' => date(DATE_ATOM),
                'fromCommit' => $this->commit,
                'virions' => $injected,
            ],
            $stub,
            (bool) ($project->options['compressBuilds'] ?? !$fullGzip),
            $fullGzip === false ? 0 : (is_int($fullGzip) && $fullGzip >= 1 && $fullGzip <= 9 ? $fullGzip : 9)
        );
        $sha256 = (string) hash_file('sha256', $path);
        file_put_contents("$path.sha256", $sha256 . '  ' . basename($path) . "\n");
        $size = (int) filesize($path);
        $this->reporter->info(sprintf('Built %s (%d files, %.1f KiB)', $path, count($files), $size / 1024));

        return [
            'name' => $name,
            'version' => $version,
            'path' => $path,
            'project' => $project->name,
            'type' => $project->isLibrary() ? 'virion' : 'plugin',
            'apis' => $apis,
            'size' => $size,
            'sha256' => $sha256,
            'virions' => $injected,
            'phpstan' => $phpstanReport,
            'findings' => array_slice($this->reporter->findings(), $findingOffset),
        ];
    }
}
