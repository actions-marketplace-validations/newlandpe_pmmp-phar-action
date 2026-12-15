<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests;

use ChernegaSergiy\PharAction\Config\ProjectConfig;

final class ProjectConfigTest extends TestCase
{
    public function testPoggitYmlProjectsAreLoaded(): void
    {
        $root = $this->fixture([
            '.poggit.yml' => "--- # Poggit\nprojects:\n  A:\n    path: /sub/\n  B:\n    type: library\n",
        ]);
        [$a, $b] = ProjectConfig::load($root);

        self::assertSame(['A', 'sub', false], [$a->name, $a->path, $a->isLibrary()]);
        self::assertTrue($b->isLibrary());
    }
}
