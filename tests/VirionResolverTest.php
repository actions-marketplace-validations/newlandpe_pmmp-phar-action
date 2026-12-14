<?php

declare(strict_types=1);

use PharAction\Git;
use PharAction\Reporter;
use PharAction\VirionResolver;

test('the newest matching tag is used', function (): void {
    $remote = fixture(['o/r.git/virion.yml' => "name: foo\nversion: 1.0.0\nantigen: a\\Foo\n"]);
    $repo = escapeshellarg("$remote/o/r.git");
    $git = "git -C $repo -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false";
    exec("$git init -q && $git add . && $git commit -qm a && $git tag v1.0.0");
    file_put_contents("$remote/o/r.git/virion.yml", "name: foo\nversion: 1.2.0\nantigen: a\\Foo\n");
    exec("$git commit -qam b && $git tag v1.2.0");

    $resolver = new VirionResolver(new Git("file://$remote"), new Reporter(), fixture([]));
    same('1.2.0', $resolver->resolve(['src' => 'o/r/foo', 'version' => '^1.0'], ['5.0.0'], 'x', 'y')->version);
    same('1.0.0', $resolver->resolve(['src' => 'o/r/foo', 'version' => '~1.0.0'], ['5.0.0'], 'x', 'y')->version);
});
