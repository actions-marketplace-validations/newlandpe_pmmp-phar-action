<?php

declare(strict_types=1);

namespace PharAction;

/** Resolves and caches a PocketMine-MP PHAR matching the project's declared API. */
final class PmmpResolver
{
    private const MAX_CANDIDATES = 5;

    /** @var list<string>|null */
    private ?array $tagsCache = null;

    public function __construct(
        private readonly Git $git,
        private readonly Reporter $reporter,
        private readonly string $cacheDirectory,
        private readonly string $token = '',
        private readonly string $repository = 'pmmp/PocketMine-MP',
        private readonly string $downloadBaseUrl = 'https://github.com/'
    ) {
    }

    /** @param list<string> $apis */
    public function resolve(array $apis, string $override = ''): string
    {
        if ($override !== '' && (is_file($override) || is_dir($override))) {
            return (string) realpath($override);
        }
        if ($override !== '') {
            $tag = Semver::isVersion($override) ? ltrim($override, 'v') : $override;
            if (preg_match('/^[A-Za-z0-9._-]+$/', $tag) !== 1 || str_contains($tag, '..')) {
                throw new BuildException("Invalid PocketMine-MP version: $override");
            }
            $path = $this->download($tag);
            if ($path === null) {
                throw new BuildException("Could not download PocketMine-MP.phar for version $tag");
            }
            $this->reporter->info("Using PocketMine-MP $tag for PHPStan");
            return $path;
        }

        $target = self::highestApi($apis);
        $allowPrerelease = str_contains($target, '-');
        $candidates = array_values(array_filter(
            $this->tags(),
            static fn (string $tag): bool => Semver::isVersion($tag)
                && ($allowPrerelease || !str_contains($tag, '-'))
                && Semver::satisfies($tag, "^$target")
        ));
        usort($candidates, static fn (string $a, string $b): int => Semver::compare($b, $a));

        foreach (array_slice($candidates, 0, self::MAX_CANDIDATES) as $tag) {
            $path = $this->download($tag);
            if ($path !== null) {
                $this->reporter->info("Using PocketMine-MP $tag for PHPStan");
                return $path;
            }
        }
        throw new BuildException("Could not download PocketMine-MP.phar for API $target");
    }

    public static function autoloadFile(string $pmmpPath): string
    {
        $autoload = is_dir($pmmpPath) ? "$pmmpPath/vendor/autoload.php" : "phar://$pmmpPath/vendor/autoload.php";
        if (!is_file($autoload)) {
            throw new BuildException("PocketMine-MP autoloader not found in $pmmpPath");
        }
        return $autoload;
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

    private function download(string $tag): ?string
    {
        $target = $this->cacheDirectory . "/PocketMine-MP-$tag.phar";
        if (is_file($target)) {
            return $target;
        }
        if (!is_dir($this->cacheDirectory)) {
            mkdir($this->cacheDirectory, 0700, true);
        }

        $url = rtrim($this->downloadBaseUrl, '/') . "/{$this->repository}/releases/download/$tag/PocketMine-MP.phar";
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

        if ($exit !== 0 || !is_file($tmp) || filesize($tmp) === 0 || !is_file("phar://$tmp/vendor/autoload.php")) {
            @unlink($tmp);
            return null;
        }
        rename($tmp, $target);
        return $target;
    }
}
