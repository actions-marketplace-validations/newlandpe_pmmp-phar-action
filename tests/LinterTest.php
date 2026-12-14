<?php

declare(strict_types=1);

use PharAction\BuildException;
use PharAction\Linter;
use PharAction\Reporter;

test('lint warnings are collected', function (): void {
    $reporter = new Reporter();
    (new Linter($reporter))->lint('src/a/B.php', '<?php namespace a; class C {} echo 1; ?>', 'x.php', true);
    same(3, count($reporter->warnings()));
});

test('syntax errors fail the build', function (): void {
    try {
        (new Linter(new Reporter()))->lint('src/B.php', '<?php class {', 'x.php', true);
    } catch (BuildException) {
        return;
    }
    throw new RuntimeException('accepted');
});
