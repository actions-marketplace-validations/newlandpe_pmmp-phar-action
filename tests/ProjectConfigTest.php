<?php

declare(strict_types=1);

use PharAction\ProjectConfig;

test('.poggit.yml projects are loaded', function (): void {
    $root = fixture(['.poggit.yml' => "--- # Poggit\nprojects:\n  A:\n    path: /sub/\n  B:\n    type: library\n"]);
    [$a, $b] = ProjectConfig::load($root);
    same(['A', 'sub', false], [$a->name, $a->path, $a->isLibrary()]);
    same(true, $b->isLibrary());
});
