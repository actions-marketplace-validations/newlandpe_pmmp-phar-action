<?php

declare(strict_types=1);

namespace PharAction;

final class Git
{
    public function __construct(
        private readonly string $baseUrl = 'https://github.com/',
        private readonly string $token = ''
    ) {
    }

    public function url(string $owner, string $repo): string
    {
        return rtrim($this->baseUrl, '/') . "/$owner/$repo.git";
    }

    /** @return list<string> tag names */
    public function tags(string $url): array
    {
        preg_match_all('~refs/tags/(\S+?)(?:\^\{\})?$~m', $this->run(['ls-remote', '--tags', '--', $url]), $matches);
        return array_values(array_unique($matches[1]));
    }

    /** Fetches one branch, tag or commit without history and returns its commit SHA. */
    public function checkout(string $url, string $ref, string $directory): string
    {
        if (str_starts_with($ref, '-')) {
            throw new BuildException("Invalid git ref: $ref");
        }
        $this->run(['init', '-q', $directory]);
        $this->run(['-C', $directory, 'fetch', '-q', '--depth', '1', '--', $url, $ref]);
        $this->run(['-C', $directory, 'checkout', '-q', 'FETCH_HEAD']);
        return trim($this->run(['-C', $directory, 'rev-parse', 'HEAD']));
    }

    /** @param list<string> $arguments */
    private function run(array $arguments): string
    {
        $env = getenv();
        $env['GIT_TERMINAL_PROMPT'] = '0';
        // The token travels in the environment, never in a URL or on the command line.
        if ($this->token !== '' && $this->baseUrl === 'https://github.com/') {
            // The empty value drops any header set earlier: GitHub rejects two Authorization headers.
            $headers = ['', 'AUTHORIZATION: basic ' . base64_encode("x-access-token:{$this->token}")];
            $count = (int) ($env['GIT_CONFIG_COUNT'] ?? 0);
            foreach ($headers as $header) {
                $env["GIT_CONFIG_KEY_$count"] = 'http.https://github.com/.extraheader';
                $env["GIT_CONFIG_VALUE_$count"] = $header;
                $count++;
            }
            $env['GIT_CONFIG_COUNT'] = (string) $count;
        }
        $errors = tmpfile();
        $process = proc_open(['git', ...$arguments], [1 => ['pipe', 'w'], 2 => $errors], $pipes, sys_get_temp_dir(), $env);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            rewind($errors);
            throw new BuildException('git ' . implode(' ', $arguments) . ' failed: ' . trim((string) stream_get_contents($errors)));
        }
        return $output;
    }
}
