<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Config;

use ChernegaSergiy\PharAction\BuildException;
use ChernegaSergiy\PharAction\Support\Paths;

/** One entry of the `projects` map in .poggit.yml. */
final class ProjectConfig
{
    /** @param array<string, mixed> $options */
    public function __construct(
        public readonly string $name,
        public readonly string $path,
        public readonly array $options = []
    ) {
    }

    public function isLibrary(): bool
    {
        return ($this->options['type'] ?? 'plugin') === 'library';
    }

    /** @return list<self> */
    public static function load(string $root): array
    {
        foreach (['.poggit.yml', '.poggit/.poggit.yml'] as $name) {
            if (!is_file("$root/$name")) {
                continue;
            }
            $data = Yaml::file("$root/$name");
            $projects = [];
            foreach ((array) ($data['projects'] ?? []) as $project => $options) {
                $options = (array) $options;
                $projects[] = new self((string) $project, Paths::normalize((string) ($options['path'] ?? '')), $options);
            }
            if ($projects === []) {
                throw new BuildException("$name declares no projects");
            }
            return $projects;
        }
        return [];
    }
}
