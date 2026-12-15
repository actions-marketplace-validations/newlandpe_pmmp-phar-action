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

namespace ChernegaSergiy\PharAction\Library;

use ChernegaSergiy\PharAction\BuildException;
use ChernegaSergiy\PharAction\Config\ProjectConfig;
use ChernegaSergiy\PharAction\Config\Yaml;
use ChernegaSergiy\PharAction\Support\Paths;
use ChernegaSergiy\PharAction\Support\Semver;

/** A virion checked out on disk. */
final class Virion
{
    /**
     * @param list<string>|null    $apis    null when the virion declares no API restriction
     * @param array<string, mixed> $options its .poggit.yml project entry, for nested libs
     */
    public function __construct(
        public readonly string $directory,
        public readonly string $name,
        public readonly string $version,
        public readonly string $antigen,
        public readonly ?array $apis,
        public readonly array $options = [],
        public readonly string $origin = ''
    ) {
    }

    /** @param array<string, mixed> $options */
    public static function load(string $directory, array $options = [], string $origin = ''): self
    {
        $data = Yaml::file("$directory/virion.yml");
        foreach (['name', 'version', 'antigen'] as $key) {
            if (!isset($data[$key])) {
                throw new BuildException("virion.yml is missing the '$key' attribute");
            }
        }
        $antigen = trim((string) $data['antigen'], '\\');
        if (preg_match('/^\w+(\\\\\w+)*$/', $antigen) !== 1) {
            throw new BuildException("virion.yml has an invalid antigen: $antigen");
        }
        $apis = isset($data['api']) ? array_values(array_map('strval', (array) $data['api'])) : null;
        return new self($directory, (string) $data['name'], (string) $data['version'], $antigen, $apis, $options, $origin);
    }

    /**
     * Finds a project inside a virion repository the way Poggit named it.
     *
     * @return self|null null when the repository has no such virion
     */
    public static function find(string $root, string $project, string $origin = ''): ?self
    {
        foreach (ProjectConfig::load($root) as $config) {
            if (strcasecmp($config->name, $project) === 0) {
                $directory = Paths::join($root, $config->path);
                return is_file("$directory/virion.yml") ? self::load($directory, $config->options, $origin) : null;
            }
        }
        foreach ([$project, ''] as $candidate) {
            $directory = Paths::join($root, $candidate);
            if (is_file("$directory/virion.yml")) {
                return self::load($directory, [], $origin);
            }
        }
        return null;
    }

    /** @param list<string> $pluginApis */
    public function supports(array $pluginApis): bool
    {
        if ($this->apis === null) {
            return true;
        }
        foreach ($pluginApis as $pluginApi) {
            foreach ($this->apis as $api) {
                if (Semver::satisfies($pluginApi, "^$api")) {
                    continue 2;
                }
            }
            return false;
        }
        return true;
    }
}
