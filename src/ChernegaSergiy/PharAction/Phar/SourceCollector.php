<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Phar;

use ChernegaSergiy\PharAction\BuildException;
use ChernegaSergiy\PharAction\Config\ProjectConfig;
use ChernegaSergiy\PharAction\Support\Paths;

/** Selects a plugin's files with the include and exclude rules of .poggit.yml. */
final class SourceCollector
{
    /** @return array<string, array{string, string}> PHAR name => [path in repository, contents] */
    public static function collect(string $root, ProjectConfig $project): array
    {
        $options = $project->options;
        // A leading slash means "from the repository root", otherwise from the project.
        $resolve = static fn (string $path): string => Paths::normalize(
            str_starts_with($path, '/') ? $path : "{$project->path}/$path"
        );

        $directories = ['src' => 'src', 'resources' => 'resources'];
        $files = [];
        foreach ($directories as $in => $out) {
            unset($directories[$in]);
            $directories[$resolve($in)] = $out;
        }
        foreach ((array) ($options['includeDirs'] ?? []) as $from => $to) {
            [$from, $to] = is_int($from) ? [(string) $to, '='] : [$from, (string) $to];
            $directories[$resolve($from)] = Paths::normalize($to === '=' ? $from : $to);
        }

        $excludedFiles = array_map($resolve, array_map('strval', (array) ($options['excludeFiles'] ?? [])));
        $excludedDirs = array_map($resolve, array_map('strval', (array) ($options['excludeDirs'] ?? [])));

        foreach ($directories as $in => $out) {
            $in = (string) $in;
            foreach (Paths::files(Paths::join($root, $in), $root) as $name => $path) {
                $repoPath = ltrim("$in/$name", '/');
                if (in_array($repoPath, $excludedFiles, true)) {
                    continue;
                }
                foreach ($excludedDirs as $excluded) {
                    if (str_starts_with($repoPath, "$excluded/")) {
                        continue 2;
                    }
                }
                $files[ltrim("$out/$name", '/')] = [$repoPath, (string) file_get_contents($path)];
            }
        }

        foreach ((array) ($options['includeFiles'] ?? []) as $from => $to) {
            [$from, $to] = is_int($from) ? [(string) $to, '='] : [$from, (string) $to];
            $repoPath = $resolve($from);
            $files[Paths::normalize($to === '=' ? $from : $to)] = [$repoPath, self::read($root, $repoPath)];
        }

        foreach (["{$project->path}/LICENSE", 'LICENSE'] as $license) {
            $path = Paths::join($root, $license);
            if (!isset($files['LICENSE']) && is_file($path)) {
                $files['LICENSE'] = [ltrim($license, '/'), self::read($root, $license)];
            }
        }
        return $files;
    }

    public static function read(string $root, string $repoPath): string
    {
        $path = Paths::join($root, $repoPath);
        $real = realpath($path);
        if ($real === false || !is_file($real) || !str_starts_with($real, realpath($root) . '/')) {
            throw new BuildException("Missing file, or a symlink leaving the repository: $repoPath");
        }
        return (string) file_get_contents($real);
    }
}
