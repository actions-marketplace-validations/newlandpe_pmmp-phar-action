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
}
