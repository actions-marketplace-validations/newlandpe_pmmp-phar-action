<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Library;

use ChernegaSergiy\PharAction\Library\Virion;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class VirionTest extends TestCase
{
    public function testVirionsAreFoundByPoggitProjectName(): void
    {
        $root = $this->fixture([
            '.poggit.yml' => "projects:\n  libFoo:\n    path: lib\n    type: library\n",
            'lib/virion.yml' => "name: foo\nversion: 1.0.0\nantigen: a\\Foo\napi: [4.0.0, 5.0.0]\n",
        ]);
        $virion = Virion::find($root, 'libfoo');

        self::assertNotNull($virion);
        self::assertSame('a\Foo', $virion->antigen);
        self::assertTrue($virion->supports(['5.1.0']));
        self::assertFalse($virion->supports(['3.0.0']));
    }
}
