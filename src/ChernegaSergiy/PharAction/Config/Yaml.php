<?php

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
