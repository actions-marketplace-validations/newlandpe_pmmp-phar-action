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

namespace ChernegaSergiy\PharAction\Config;

use ChernegaSergiy\PharAction\BuildException;
use ChernegaSergiy\PharAction\Reporting\Reporter;

final class PluginManifest
{
    /**
     * @param list<string> $apis
     * @param list<string> $depends
     * @param list<string> $softDepends
     */
    private function __construct(
        public readonly string $name,
        public readonly string $version,
        public readonly string $main,
        public readonly array $apis,
        public readonly string $sourcePrefix,
        public readonly array $depends = [],
        public readonly array $softDepends = []
    ) {
    }

    public static function parse(string $yaml, Reporter $reporter): self
    {
        $data = Yaml::parse($yaml, 'plugin.yml');
        foreach (['name', 'version', 'main', 'api'] as $key) {
            if (!isset($data[$key])) {
                throw new BuildException("plugin.yml is missing the '$key' attribute");
            }
        }
        $main = (string) $data['main'];
        if (preg_match('/^(\w+\\\\)+\w+$/', $main) !== 1) {
            throw new BuildException("plugin.yml 'main' is not a namespaced class name: $main");
        }
        $name = (string) $data['name'];
        if (preg_match('/^[A-Za-z0-9 _.-]+$/', $name) !== 1) {
            throw new BuildException("Plugin name contains characters PocketMine-MP rejects: $name");
        }
        foreach (['pocketmine', 'minecraft', 'mojang'] as $word) {
            if (stripos($name, $word) !== false) {
                $reporter->warning("Plugin name contains the restricted word '$word'", 'plugin.yml');
            }
        }
        $apis = array_values(array_map('strval', (array) $data['api']));
        $majors = array_map(static fn (string $api): string => explode('.', $api)[0], $apis);
        if (count($majors) !== count(array_unique($majors))) {
            $reporter->warning("plugin.yml lists several APIs of the same major version; keep only the lowest", 'plugin.yml');
        }
        return new self(
            $name,
            (string) $data['version'],
            $main,
            $apis,
            trim((string) ($data['src-namespace-prefix'] ?? ''), '\\'),
            self::stringList($data['depend'] ?? []),
            self::stringList($data['softdepend'] ?? [])
        );
    }

    /** @return list<string> */
    public function allDepends(): array
    {
        return array_values(array_unique([...$this->depends, ...$this->softDepends]));
    }

    /** @return list<string> */
    private static function stringList(mixed $raw): array
    {
        $items = array_filter(array_map(static fn (mixed $v): string => trim((string) $v), (array) $raw), static fn (string $v): bool => $v !== '');
        return array_values(array_unique($items));
    }

    public function namespacePrefix(): string
    {
        return substr($this->main, 0, (int) strrpos($this->main, '\\') + 1);
    }

    /** Where PocketMine-MP expects the file of a class, honouring src-namespace-prefix. */
    public function classFile(string $class): string
    {
        if ($this->sourcePrefix !== '' && str_starts_with($class, $this->sourcePrefix . '\\')) {
            $class = substr($class, strlen($this->sourcePrefix) + 1);
        }
        return 'src/' . str_replace('\\', '/', $class) . '.php';
    }
}
