<?php

declare(strict_types=1);

use PharAction\Semver;

test('version constraints match like Composer', function (): void {
    $cases = [
        ['3.6.1', '^3.0', true], ['4.0.0', '^3.0', false], ['2.1.1', '^2.1.1', true],
        ['2.1.0', '^2.1.1', false], ['v0.1.1', '^0.1', true], ['0.2.0', '^0.1', false],
        ['1.4.0', '~1.2', true], ['1.3.0', '~1.2.0', false], ['1.2.9', '1.2.*', true],
        ['2.0.0', '>=1.0 <2.0', false], ['2.0.0', '^1.0 || ^2.0', true], ['1.0.0', '1.0', true],
        ['2.0.0-beta', '^1.0', false], ['3.0.0', '*', true],
    ];
    foreach ($cases as [$version, $constraint, $expected]) {
        if (Semver::satisfies($version, $constraint) !== $expected) {
            throw new RuntimeException("$version vs $constraint");
        }
    }
});
