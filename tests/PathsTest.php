<?php

declare(strict_types=1);

use PharAction\BuildException;
use PharAction\Paths;

test('paths are normalized', function (): void {
    same('a/c', Paths::normalize('./a//b/../c/'));
});

test('paths cannot leave the repository', function (): void {
    try {
        Paths::normalize('a/../../etc');
    } catch (BuildException) {
        return;
    }
    throw new RuntimeException('traversal was accepted');
});
