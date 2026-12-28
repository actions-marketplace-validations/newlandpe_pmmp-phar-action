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

namespace Newlandpe\PharAction\Analysis;

use Newlandpe\PharAction\BuildException;
use Newlandpe\PharAction\Reporting\Reporter;
use Newlandpe\PharAction\Support\Git;
use Newlandpe\PharAction\Support\Semver;

/** Resolves and caches a PocketMine-MP PHAR matching the project's declared API. */
final class PmmpResolver
{
    public const DEFAULT_REPOSITORY = 'pmmp/PocketMine-MP';

    private const REPOSITORY_ALIASES = [
        'pmmp' => 'pmmp/PocketMine-MP',
        'pocketmine' => 'pmmp/PocketMine-MP',
        'pocketmine-mp' => 'pmmp/PocketMine-MP',
        'axolotl' => 'axolotl-pm/PocketMine-MP',
        'axolotl-pm' => 'axolotl-pm/PocketMine-MP',
        'altay' => 'altayofficial/Altay',
    ];

    /** Release assets of the servers that do not name theirs PocketMine-MP.phar, by lowercase repository. */
    private const ASSET_NAMES = [
        'altayofficial/altay' => 'Altay.phar',
    ];

    private const MAX_CANDIDATES = 5;

    private readonly string $repository;

    /** @var list<string>|null */
    private ?array $tagsCache = null;

    private ?string $lastLabel = null;

    public function __construct(
        private readonly Git $git,
        private readonly Reporter $reporter,
        private readonly string $cacheDirectory,
        private readonly string $token = '',
        string $repository = self::DEFAULT_REPOSITORY,
        private readonly string $downloadBaseUrl = 'https://github.com/'
    ) {
        $this->repository = self::normalizeRepository($repository);
    }

    public static function normalizeRepository(string $repository): string
    {
        $trimmed = trim(trim($repository), '/');
        if ($trimmed === '') {
            return self::DEFAULT_REPOSITORY;
        }
        $lower = strtolower($trimmed);
        if (isset(self::REPOSITORY_ALIASES[$lower])) {
            return self::REPOSITORY_ALIASES[$lower];
        }
        if (preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $trimmed) !== 1 || str_contains($trimmed, '..')) {
            throw new BuildException("Invalid PocketMine-MP repository: $repository");
        }
        return $trimmed;
    }

    /** @param list<string> $apis */
    public function resolve(array $apis, string $override = ''): string
    {
        if ($override !== '' && (is_file($override) || is_dir($override))) {
            $resolved = (string) realpath($override);
            $this->lastLabel = basename($resolved);
            return $resolved;
        }
        if ($override !== '') {
            $tag = self::normalizeTagOverride($override);
            $result = $this->download($tag);
            if ($result === null) {
                $source = $this->isDefaultRepository() ? $this->assetName() : "{$this->repository} {$this->assetName()}";
                throw new BuildException("Could not download $source for version $tag");
            }
            $this->logResolved($tag, $result['cached']);
            return $result['path'];
        }

        $target = self::highestApi($apis);
        foreach ($this->candidateTags($apis) as $tag) {
            $result = $this->download($tag);
            if ($result !== null) {
                $this->logResolved($tag, $result['cached']);
                return $result['path'];
            }
        }
        $source = $this->isDefaultRepository() ? $this->assetName() : "{$this->repository} {$this->assetName()}";
        throw new BuildException("Could not download $source for API $target");
    }

    /** @param list<list<string>> $apiSets */
    public function cacheKey(array $apiSets, string $override = ''): ?string
    {
        if ($apiSets === []) {
            return null;
        }
        if ($override !== '' && (is_file($override) || is_dir($override))) {
            return null;
        }
        if ($override !== '') {
            return $this->cachePrefix() . self::normalizeTagOverride($override);
        }

        $tags = [];
        foreach ($apiSets as $apis) {
            $candidates = $this->candidateTags($apis);
            if ($candidates !== [] && !in_array($candidates[0], $tags, true)) {
                $tags[] = $candidates[0];
            }
        }
        if ($tags === []) {
            return null;
        }
        usort($tags, static fn (string $a, string $b): int => Semver::compare($a, $b));
        return $this->cachePrefix() . implode('_', $tags);
    }

    public function lastLabel(): ?string
    {
        return $this->lastLabel;
    }

    public static function autoloadFile(string $pmmpPath): string
    {
        $autoload = is_dir($pmmpPath) ? "$pmmpPath/vendor/autoload.php" : "phar://$pmmpPath/vendor/autoload.php";
        if (!is_file($autoload)) {
            throw new BuildException("PocketMine-MP autoloader not found in $pmmpPath");
        }
        return $autoload;
    }

    /**
     * @param list<string> $apis
     * @return list<string>
     */
    private function candidateTags(array $apis): array
    {
        $target = self::highestApi($apis);
        $allowPrerelease = str_contains($target, '-');
        $candidates = array_values(array_filter(
            $this->tags(),
            static fn (string $tag): bool => Semver::isVersion($tag)
                && ($allowPrerelease || !str_contains($tag, '-'))
                && Semver::satisfies($tag, "^$target")
        ));
        usort($candidates, static fn (string $a, string $b): int => Semver::compare($b, $a));
        return array_slice($candidates, 0, self::MAX_CANDIDATES);
    }

    private static function normalizeTagOverride(string $override): string
    {
        $tag = Semver::isVersion($override) ? ltrim($override, 'v') : $override;
        if (preg_match('/^[A-Za-z0-9._-]+$/', $tag) !== 1 || str_contains($tag, '..')) {
            throw new BuildException("Invalid PocketMine-MP version: $override");
        }
        return $tag;
    }

    private function isDefaultRepository(): bool
    {
        return strcasecmp($this->repository, self::DEFAULT_REPOSITORY) === 0;
    }

    private function assetName(): string
    {
        return self::ASSET_NAMES[strtolower($this->repository)] ?? 'PocketMine-MP.phar';
    }

    private function repositorySlug(): string
    {
        return strtolower(str_replace('/', '-', $this->repository));
    }

    private function cachePrefix(): string
    {
        return $this->isDefaultRepository() ? 'pmmp-phar-v1-' : 'pmmp-phar-v1-' . $this->repositorySlug() . '-';
    }

    private function logResolved(string $tag, bool $cached): void
    {
        $source = $this->isDefaultRepository() ? 'PocketMine-MP' : $this->repository;
        $this->lastLabel = ($this->isDefaultRepository() ? $tag : "{$this->repository}@$tag") . ($cached ? ' (cached)' : ' (downloaded)');
        $action = $cached ? 'Using cached' : 'Downloaded';
        $this->reporter->info("$action $source $tag for PHPStan");
    }

    /** @param list<string> $apis */
    private static function highestApi(array $apis): string
    {
        if ($apis === []) {
            return '5.0.0';
        }
        $best = $apis[0];
        foreach ($apis as $api) {
            if (Semver::compare($api, $best) > 0) {
                $best = $api;
            }
        }
        return $best;
    }

    /** @return list<string> */
    private function tags(): array
    {
        if ($this->tagsCache !== null) {
            return $this->tagsCache;
        }
        $parts = explode('/', trim($this->repository, '/'), 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new BuildException("Invalid PocketMine-MP repository: {$this->repository}");
        }
        return $this->tagsCache = $this->git->tags($this->git->url($parts[0], $parts[1]));
    }

    /** @return array{path: string, cached: bool}|null */
    private function download(string $tag): ?array
    {
        $filename = $this->isDefaultRepository() ? "PocketMine-MP-$tag.phar" : $this->repositorySlug() . "-$tag.phar";
        $target = $this->cacheDirectory . "/$filename";
        if (is_file($target)) {
            if (self::isValidPhar($target)) {
                return ['path' => $target, 'cached' => true];
            }
            @unlink($target);
        }
        if (!is_dir($this->cacheDirectory)) {
            mkdir($this->cacheDirectory, 0700, true);
        }

        $url = rtrim($this->downloadBaseUrl, '/') . "/{$this->repository}/releases/download/$tag/" . $this->assetName();
        $tmp = "$target." . bin2hex(random_bytes(4)) . '.tmp.phar';
        $command = ['curl', '-fsSL', '-o', $tmp];
        $useStdin = $this->token !== '' && str_starts_with($url, 'https://github.com/');
        if ($useStdin) {
            $command[] = '-K';
            $command[] = '-';
        }
        $command[] = '--';
        $command[] = $url;

        $descriptors = [
            0 => $useStdin ? ['pipe', 'r'] : ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return null;
        }
        if ($useStdin) {
            fwrite($pipes[0], "header = \"Authorization: Bearer {$this->token}\"\n");
            fclose($pipes[0]);
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        if ($exit !== 0 || !self::isValidPhar($tmp)) {
            @unlink($tmp);
            return null;
        }
        rename($tmp, $target);
        return ['path' => $target, 'cached' => false];
    }

    private static function isValidPhar(string $path): bool
    {
        if (!is_file($path) || filesize($path) === 0) {
            return false;
        }
        try {
            $phar = new \Phar($path);
            return isset($phar['vendor/autoload.php']);
        } catch (\UnexpectedValueException|\PharException) {
            return false;
        }
    }
}
