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

/** The subset of Composer version constraints used in .poggit.yml. */
final class Semver
{
    public static function isVersion(string $version): bool
    {
        return preg_match('/^v?\d+(\.\d+){0,3}(-[0-9A-Za-z.-]+)?(\+[0-9A-Za-z.-]+)?$/', $version) === 1;
    }

    public static function compare(string $a, string $b): int
    {
        return version_compare(self::canonical($a), self::canonical($b));
    }

    public static function satisfies(string $version, string $constraint): bool
    {
        if (!self::isVersion($version)) {
            return false;
        }
        foreach (preg_split('/\s*\|\|?\s*/', trim($constraint)) as $alternative) {
            $alternative = preg_replace('/(>=|<=|!=|>|<|=|\^|~)\s+/', '$1', trim($alternative));
            foreach (preg_split('/[\s,]+/', $alternative, -1, PREG_SPLIT_NO_EMPTY) as $part) {
                if (!self::matches($version, $part)) {
                    continue 2;
                }
            }
            return true;
        }
        return false;
    }

    private static function matches(string $version, string $part): bool
    {
        if ($part === '*') {
            return true;
        }
        if (preg_match('/^(>=|<=|!=|>|<|=|\^|~)?v?(\d+(?:\.(?:\d+|[x*]))*(?:-[0-9A-Za-z.-]+)?)$/', $part, $m) !== 1) {
            throw new BuildException("Unsupported version constraint: $part");
        }
        [, $operator, $wanted] = $m;
        if (preg_match('/^(.*?)\.[x*]/', $wanted, $wildcard) === 1) {
            [$operator, $wanted] = ['~', $wildcard[1] . '.0'];
        }
        $numbers = array_map('intval', explode('.', explode('-', $wanted)[0]));

        switch ($operator) {
            case '^':
                // The first non-zero component must not change.
                $index = 0;
                while ($index < count($numbers) - 1 && $numbers[$index] === 0) {
                    $index++;
                }
                return self::inRange($version, $wanted, $numbers, $index);
            case '~':
                return self::inRange($version, $wanted, $numbers, max(0, count($numbers) - 2));
            default:
                return version_compare(self::canonical($version), self::canonical($wanted), $operator === '' ? '=' : $operator);
        }
    }

    /** @param list<int> $numbers */
    private static function inRange(string $version, string $lower, array $numbers, int $bumped): bool
    {
        $upper = array_slice($numbers, 0, $bumped + 1);
        $upper[$bumped]++;
        return self::compare($version, $lower) >= 0
            && version_compare(self::canonical($version), self::canonical(implode('.', $upper)) . '-dev', '<');
    }

    private static function canonical(string $version): string
    {
        [$release, $suffix] = array_pad(explode('-', explode('+', ltrim($version, 'v'))[0], 2), 2, null);
        $numbers = array_pad(explode('.', $release), 4, '0');
        return implode('.', $numbers) . ($suffix === null ? '' : "-$suffix");
    }
}
