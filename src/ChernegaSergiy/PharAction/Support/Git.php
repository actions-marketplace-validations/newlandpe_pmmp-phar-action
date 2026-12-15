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

namespace ChernegaSergiy\PharAction\Support;

use ChernegaSergiy\PharAction\BuildException;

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
        // --refs drops the peeled "^{}" entries of annotated tags, so each tag is listed once.
        preg_match_all('~refs/tags/(\S+)$~m', $this->run(['ls-remote', '--tags', '--refs', '--', $url]), $matches);
        return $matches[1];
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
        $options = [];
        // The token travels in the environment, never in a URL or on the command line.
        if ($this->token !== '' && $this->baseUrl === 'https://github.com/') {
            $env['PHAR_ACTION_GIT_AUTH'] = 'AUTHORIZATION: basic ' . base64_encode("x-access-token:{$this->token}");
            // The empty value drops any header set earlier: GitHub rejects two Authorization headers.
            // It has to be a -c option, because proc_open() leaves empty variables out of the environment.
            $options = [
                '-c', 'http.https://github.com/.extraheader=',
                '--config-env=http.https://github.com/.extraheader=PHAR_ACTION_GIT_AUTH',
            ];
        }
        $errors = tmpfile();
        $process = proc_open(['git', ...$options, ...$arguments], [1 => ['pipe', 'w'], 2 => $errors], $pipes, sys_get_temp_dir(), $env);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            rewind($errors);
            throw new BuildException('git ' . implode(' ', $arguments) . ' failed: ' . trim((string) stream_get_contents($errors)));
        }
        return $output;
    }
}
