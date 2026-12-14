<?php

declare(strict_types=1);

use PharAction\ProjectConfig;
use PharAction\SourceCollector;

test('include and exclude rules are applied', function (): void {
    $root = fixture([
        'p/src/A.php' => 'a', 'p/src/skip/B.php' => 'b', 'shared/c.txt' => 'c', 'd.txt' => 'd', 'LICENSE' => 'l',
    ]);
    $files = SourceCollector::collect($root, new ProjectConfig('P', 'p', [
        'excludeDirs' => ['src/skip'],
        'includeDirs' => ['/shared' => 'extra'],
        'includeFiles' => ['/d.txt' => 'resources/d.txt'],
    ]));
    ksort($files);
    same(['LICENSE', 'extra/c.txt', 'resources/d.txt', 'src/A.php'], array_keys($files));
});
