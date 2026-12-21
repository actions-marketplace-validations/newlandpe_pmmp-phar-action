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

use ChernegaSergiy\PharAction\Analysis\PhpStan;
use ChernegaSergiy\PharAction\Analysis\PluginDepResolver;
use ChernegaSergiy\PharAction\Analysis\PmmpResolver;
use ChernegaSergiy\PharAction\BuildException;
use ChernegaSergiy\PharAction\Builder;
use ChernegaSergiy\PharAction\Config\ProjectConfig;
use ChernegaSergiy\PharAction\Config\Yaml;
use ChernegaSergiy\PharAction\Reporting\JobSummary;
use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Support\Git;
use ChernegaSergiy\PharAction\Support\Paths;

require __DIR__ . '/../vendor/autoload.php';

$input = static fn (string $name, string $default = ''): string => getenv("INPUT_$name") ?: $default;
$reporter = new Reporter();
$work = (getenv('RUNNER_TEMP') ?: sys_get_temp_dir()) . '/pmmp-phar-' . bin2hex(random_bytes(6));
$built = [];
$failure = null;
$exitCode = 0;

try {
    $root = realpath(getenv('GITHUB_WORKSPACE') ?: (string) getcwd());
    mkdir($work, 0700, true);

    $projects = ProjectConfig::load($root);
    if ($projects === []) {
        $path = Paths::normalize($input('PATH'));
        $directory = Paths::join($root, $path);
        $manifest = is_file("$directory/virion.yml") ? 'virion' : 'plugin';
        $name = (string) (Yaml::file("$directory/$manifest.yml")['name'] ?? '');
        $projects = [new ProjectConfig($name, $path, $manifest === 'virion' ? ['type' => 'library'] : [])];
    }
    $allProjects = $projects;
    $wanted = $input('PROJECT');
    if ($wanted !== '') {
        $projects = array_values(array_filter($projects, static fn (ProjectConfig $p): bool => $p->name === $wanted));
        if ($projects === []) {
            throw new BuildException("No project named '$wanted' in .poggit.yml");
        }
    }

    $output = $input('OUTPUT_DIR', 'build');
    if (!str_starts_with($output, '/')) {
        $output = "$root/$output";
    }
    $token = $input('TOKEN');
    putenv('INPUT_TOKEN');
    unset($_ENV['INPUT_TOKEN'], $_SERVER['INPUT_TOKEN']);
    $git = new Git('https://github.com/', $token);
    $phpstan = null;
    $pluginDeps = null;
    $extraDeps = [];
    $phpstanFail = $input('PHPSTAN_FAIL') === 'true';
    if ($input('PHPSTAN', 'true') !== 'false') {
        $timeoutRaw = trim($input('PHPSTAN_TIMEOUT', '600'));
        if (!ctype_digit($timeoutRaw)) {
            throw new BuildException("Invalid phpstan-timeout: $timeoutRaw");
        }
        $pmmp = new PmmpResolver(
            $git,
            $reporter,
            $input('PMMP_CACHE_DIR') ?: "$work/pmmp-cache",
            $token,
            $input('PMMP_REPO', PmmpResolver::DEFAULT_REPOSITORY)
        );
        $phpstan = new PhpStan(
            $pmmp,
            $reporter,
            $root,
            $work,
            $input('PHPSTAN_LEVEL', '5'),
            $input('PHPSTAN_CONFIG'),
            $input('PMMP_VERSION'),
            null,
            null,
            (int) $timeoutRaw,
            $phpstanFail
        );
        $pluginDeps = new PluginDepResolver($git, $reporter, $root, $work, $token);
        $extraDeps = PluginDepResolver::parseInput($input('PHPSTAN_DEPS'));
    }
    [$owner, $repo] = array_pad(explode('/', (string) getenv('GITHUB_REPOSITORY'), 2), 2, '');
    $builder = new Builder(
        $root,
        rtrim($output, '/'),
        $work,
        $reporter,
        $git,
        (string) getenv('GITHUB_SHA'),
        $owner,
        $repo,
        $phpstan,
        $pluginDeps,
        $extraDeps,
        $allProjects
    );

    foreach ($projects as $project) {
        $reporter->info("::group::Build {$project->name}");
        $built[] = $builder->build($project);
        $reporter->info('::endgroup::');
    }

    if ($phpstanFail && $reporter->findings('phpstan') !== []) {
        throw new BuildException(count($reporter->findings('phpstan')) . ' PHPStan issue(s) found');
    }
    if ($input('STRICT') === 'true' && $reporter->warnings() !== []) {
        throw new BuildException(count($reporter->warnings()) . ' warning(s) with strict mode enabled');
    }

    $outputs = getenv('GITHUB_OUTPUT');
    if ($outputs !== false) {
        $delimiter = 'EOF_' . bin2hex(random_bytes(8));
        $single = static fn (string $value): string => str_replace(["\r", "\n"], '', $value);
        file_put_contents($outputs, implode("\n", [
            'phar=' . $single($built[0]['path']),
            'name=' . $single($built[0]['name']),
            'version=' . $single($built[0]['version']),
            "phars<<$delimiter",
            ...array_column($built, 'path'),
            $delimiter,
        ]) . "\n", FILE_APPEND);
    }
} catch (BuildException $e) {
    $failure = $e->getMessage();
    $reporter->error($failure);
    $exitCode = 1;
} finally {
    if ($input('SUMMARY', 'true') !== 'false') {
        $summaryPath = getenv('GITHUB_STEP_SUMMARY');
        if ($summaryPath !== false && $summaryPath !== '' && ($built !== [] || $failure !== null)) {
            JobSummary::write($summaryPath, $built, $failure);
        }
    }
    Paths::remove($work);
}
if ($exitCode !== 0) {
    exit($exitCode);
}
