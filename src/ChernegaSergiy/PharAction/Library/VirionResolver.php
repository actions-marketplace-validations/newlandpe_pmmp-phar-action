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
use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Support\Git;
use ChernegaSergiy\PharAction\Support\Semver;

/**
 * Replaces Poggit's virion build database with git: the newest tag satisfying
 * the constraint wins, and the default branch is used only when no tag does.
 */
final class VirionResolver
{
    private const MAX_CANDIDATES = 20;

    public function __construct(
        private readonly Git $git,
        private readonly Reporter $reporter,
        private readonly string $workDirectory
    ) {
    }

    /**
     * @param array<string, mixed> $lib        one entry of `libs`
     * @param list<string>         $pluginApis
     */
    public function resolve(array $lib, array $pluginApis, string $owner, string $repo): Virion
    {
        $parts = preg_split('~/~', (string) ($lib['src'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        if ($parts === [] || count($parts) > 3) {
            throw new BuildException("Each lib needs a 'src' of the form owner/repo/project");
        }
        $project = array_pop($parts);
        $repo = array_pop($parts) ?? $repo;
        $owner = array_pop($parts) ?? $owner;
        foreach ([$owner, $repo, $project] as $part) {
            if (preg_match('/^(?!\.\.?$)[\w.-]+$/', $part) !== 1) {
                throw new BuildException("Cannot resolve virion '{$lib['src']}': write it as owner/repo/project");
            }
        }

        $url = $this->git->url($owner, $repo);
        $constraint = (string) ($lib['version'] ?? '*');
        $branch = (string) ($lib['branch'] ?? '');
        $pinned = (string) ($lib['ref'] ?? (in_array($branch, ['', '*', '%', ':default'], true) ? '' : $branch));

        foreach ($pinned !== '' ? [$pinned] : $this->candidates($url, $constraint) as $ref) {
            $directory = $this->workDirectory . '/' . bin2hex(random_bytes(8));
            $sha = $this->git->checkout($url, $ref, $directory);
            $virion = Virion::find($directory, $project, "$owner/$repo@$sha");
            if ($virion === null || !Semver::satisfies($virion->version, $constraint) || !$virion->supports($pluginApis)) {
                continue;
            }
            if ($ref === 'HEAD') {
                $this->reporter->warning("No tag of $owner/$repo satisfies '$constraint' and the plugin API(s); using the default branch at $sha. Set 'ref' to pin it.");
            }
            $this->reporter->info("Using virion {$virion->name} {$virion->version} from $owner/$repo ($ref)");
            return $virion;
        }
        throw new BuildException("No version of $owner/$repo/$project satisfies '$constraint' and the plugin API(s)");
    }

    /** @return list<string> refs to try, best first */
    private function candidates(string $url, string $constraint): array
    {
        $tags = array_values(array_filter(
            $this->git->tags($url),
            static fn (string $tag): bool => Semver::satisfies($tag, $constraint)
        ));
        usort($tags, static fn (string $a, string $b): int => Semver::compare($b, $a));
        $refs = array_map(static fn (string $tag): string => "refs/tags/$tag", array_slice($tags, 0, self::MAX_CANDIDATES));
        $refs[] = 'HEAD';
        return $refs;
    }
}
