<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Support;

use ChernegaSergiy\PharAction\BuildException;

final class Paths
{
    /** Normalizes a relative path and refuses one that leaves its base directory. */
    public static function normalize(string $path): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if (array_pop($parts) === null) {
                    throw new BuildException("Path escapes the repository: $path");
                }
                continue;
            }
            $parts[] = $part;
        }
        return implode('/', $parts);
    }

    public static function join(string $base, string $relative): string
    {
        $relative = self::normalize($relative);
        return $relative === '' ? rtrim($base, '/') : rtrim($base, '/') . '/' . $relative;
    }

    /**
     * Lists files under a directory. Symlinks resolving outside $root are refused,
     * so a pull request cannot pull runner files into the artifact.
     *
     * @return array<string, string> relative name => absolute path
     */
    public static function files(string $directory, string $root): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $root = (string) realpath($root);
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $path => $info) {
            $real = realpath($path);
            if ($real === false || !str_starts_with($real, $root . '/')) {
                throw new BuildException("Symlink points outside the repository: $path");
            }
            if ($info->isFile()) {
                $files[substr($path, strlen(rtrim($directory, '/')) + 1)] = $path;
            }
        }
        ksort($files);
        return $files;
    }

    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            self::remove("$path/$entry");
        }
        rmdir($path);
    }
}
