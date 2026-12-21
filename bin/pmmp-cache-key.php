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

use ChernegaSergiy\PharAction\Analysis\PmmpResolver;
use ChernegaSergiy\PharAction\Config\ProjectConfig;
use ChernegaSergiy\PharAction\Config\Yaml;
use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Support\Git;
use ChernegaSergiy\PharAction\Support\Paths;

require __DIR__ . '/../vendor/autoload.php';

$input = static fn (string $name, string $default = ''): string => getenv("INPUT_$name") ?: $default;
$emit = static function (bool $skip, string $key = ''): void {
    $lines = implode("\n", [
        'skip=' . ($skip ? 'true' : 'false'),
        "key=$key",
    ]) . "\n";
    $outputs = getenv('GITHUB_OUTPUT');
    if ($outputs !== false && $outputs !== '') {
        file_put_contents($outputs, $lines, FILE_APPEND);
    } else {
        echo $lines;
    }
};

try {
    $root = realpath(getenv('GITHUB_WORKSPACE') ?: (string) getcwd());
    if ($root === false) {
        $emit(true);
        exit(0);
    }

    $projects = ProjectConfig::load($root);
    if ($projects === []) {
        $path = Paths::normalize($input('PATH'));
        $directory = Paths::join($root, $path);
        $manifest = is_file("$directory/virion.yml") ? 'virion' : 'plugin';
        $name = is_file("$directory/$manifest.yml") ? (string) (Yaml::file("$directory/$manifest.yml")['name'] ?? '') : '';
        $projects = [new ProjectConfig($name, $path, $manifest === 'virion' ? ['type' => 'library'] : [])];
    }

    $wanted = $input('PROJECT');
    if ($wanted !== '') {
        $projects = array_values(array_filter($projects, static fn (ProjectConfig $p): bool => $p->name === $wanted));
    }

    $apiSets = [];
    foreach ($projects as $project) {
        $lint = $project->options['lint'] ?? true;
        if ($lint === false || (is_array($lint) && ($lint['phpstan'] ?? true) === false)) {
            continue;
        }
        $directory = Paths::join($root, $project->path);
        $manifestFile = $project->isLibrary() ? "$directory/virion.yml" : "$directory/plugin.yml";
        if (!is_file($manifestFile)) {
            continue;
        }
        $data = Yaml::file($manifestFile);
        $apiSets[] = isset($data['api']) ? array_values(array_map('strval', (array) $data['api'])) : [];
    }

    $resolver = new PmmpResolver(
        new Git('https://github.com/', $input('TOKEN')),
        new Reporter(),
        sys_get_temp_dir(),
        $input('TOKEN'),
        $input('PMMP_REPO', PmmpResolver::DEFAULT_REPOSITORY)
    );
    $key = $resolver->cacheKey($apiSets, $input('PMMP_VERSION'));
    if ($key === null) {
        $emit(true);
    } else {
        $emit(false, $key);
    }
} catch (\Throwable) {
    $emit(true);
}
