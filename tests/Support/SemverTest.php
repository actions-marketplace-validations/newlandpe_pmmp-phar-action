<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Support;

use ChernegaSergiy\PharAction\Support\Semver;
use ChernegaSergiy\PharAction\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class SemverTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function constraintCases(): iterable
    {
        yield 'caret minor match' => ['3.6.1', '^3.0', true];
        yield 'caret major mismatch' => ['4.0.0', '^3.0', false];
        yield 'caret patch match' => ['2.1.1', '^2.1.1', true];
        yield 'caret patch lower' => ['2.1.0', '^2.1.1', false];
        yield 'caret zero major match' => ['v0.1.1', '^0.1', true];
        yield 'caret zero major mismatch' => ['0.2.0', '^0.1', false];
        yield 'tilde minor match' => ['1.4.0', '~1.2', true];
        yield 'tilde patch mismatch' => ['1.3.0', '~1.2.0', false];
        yield 'wildcard match' => ['1.2.9', '1.2.*', true];
        yield 'and range mismatch' => ['2.0.0', '>=1.0 <2.0', false];
        yield 'or range match' => ['2.0.0', '^1.0 || ^2.0', true];
        yield 'exact short match' => ['1.0.0', '1.0', true];
        yield 'prerelease excluded' => ['2.0.0-beta', '^1.0', false];
        yield 'star wildcard' => ['3.0.0', '*', true];
    }

    #[DataProvider('constraintCases')]
    public function testVersionConstraintsMatchLikeComposer(string $version, string $constraint, bool $expected): void
    {
        self::assertSame($expected, Semver::satisfies($version, $constraint), "$version vs $constraint");
    }

    /** @return iterable<string, array{string, bool}> */
    public static function versionCases(): iterable
    {
        yield 'major only' => ['1', true];
        yield 'major minor' => ['1.2', true];
        yield 'v prefix' => ['v1.2.3', true];
        yield 'four components' => ['1.2.3.4', true];
        yield 'prerelease' => ['1.2.3-beta.1', true];
        yield 'build metadata' => ['1.2.3+build.5', true];
        yield 'dev branch' => ['dev-main', false];
        yield 'dev suffix branch' => ['1.x-dev', false];
        yield 'plain branch' => ['main', false];
        yield 'empty' => ['', false];
        yield 'bare v' => ['v', false];
        yield 'too many components' => ['1.2.3.4.5', false];
        yield 'empty component' => ['1..2', false];
    }

    #[DataProvider('versionCases')]
    public function testIsVersionAcceptsOnlyReleaseLikeTags(string $version, bool $expected): void
    {
        self::assertSame($expected, Semver::isVersion($version));
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function compareCases(): iterable
    {
        yield 'numeric not lexical' => ['1.2.3', '1.2.10', -1];
        yield 'higher major' => ['2.0', '1.9.9', 1];
        yield 'v prefix and padding are ignored' => ['v1.0', '1.0.0', 0];
        yield 'build metadata is ignored' => ['1.0.0+abc', '1.0.0', 0];
        yield 'prerelease sorts before release' => ['1.0.0-beta', '1.0.0', -1];
    }

    #[DataProvider('compareCases')]
    public function testCompareOrdersVersions(string $a, string $b, int $expected): void
    {
        self::assertSame($expected, Semver::compare($a, $b));
        self::assertSame(-$expected, Semver::compare($b, $a));
    }
}
