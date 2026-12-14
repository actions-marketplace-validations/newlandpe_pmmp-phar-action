<?php

declare(strict_types=1);

use PharAction\Virion;

test('virions are found by Poggit project name', function (): void {
    $root = fixture([
        '.poggit.yml' => "projects:\n  libFoo:\n    path: lib\n    type: library\n",
        'lib/virion.yml' => "name: foo\nversion: 1.0.0\nantigen: a\\Foo\napi: [4.0.0, 5.0.0]\n",
    ]);
    $virion = Virion::find($root, 'libfoo');
    same('a\Foo', $virion?->antigen);
    same(true, $virion->supports(['5.1.0']));
    same(false, $virion->supports(['3.0.0']));
});
