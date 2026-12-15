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

final class Yaml
{
    /** @return array<mixed> */
    public static function parse(string $yaml, string $name): array
    {
        if (!function_exists('yaml_parse')) {
            throw new BuildException('The yaml PHP extension is required');
        }
        $data = @yaml_parse($yaml);
        if (!is_array($data)) {
            throw new BuildException("$name is not a valid YAML mapping");
        }
        return $data;
    }

    /** @return array<mixed> */
    public static function file(string $path): array
    {
        if (!is_file($path)) {
            throw new BuildException("Missing file: $path");
        }
        return self::parse((string) file_get_contents($path), basename($path));
    }
}
