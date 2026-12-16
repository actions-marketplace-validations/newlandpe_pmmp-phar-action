<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Phar;

use ChernegaSergiy\PharAction\Config\ProjectConfig;
use ChernegaSergiy\PharAction\Phar\SourceCollector;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class SourceCollectorTest extends TestCase
{
    public function testIncludeAndExcludeRulesAreApplied(): void
    {
        $root = $this->fixture([
            'p/src/A.php' => 'a',
            'p/src/skip/B.php' => 'b',
            'shared/c.txt' => 'c',
            'd.txt' => 'd',
            'LICENSE' => 'l',
        ]);
        $files = SourceCollector::collect($root, new ProjectConfig('P', 'p', [
            'excludeDirs' => ['src/skip'],
            'includeDirs' => ['/shared' => 'extra'],
            'includeFiles' => ['/d.txt' => 'resources/d.txt'],
        ]));
        ksort($files);

        self::assertSame(['LICENSE', 'extra/c.txt', 'resources/d.txt', 'src/A.php'], array_keys($files));
    }
}
