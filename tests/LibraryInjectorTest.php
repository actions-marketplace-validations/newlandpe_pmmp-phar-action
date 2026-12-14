<?php

declare(strict_types=1);

use PharAction\Git;
use PharAction\LibraryInjector;
use PharAction\Reporter;
use PharAction\VirionResolver;

/** @param array<string, string> $files */
function repository(string $root, string $name, array $files): void
{
    foreach ($files as $file => $content) {
        @mkdir(dirname("$root/$name.git/$file"), 0777, true);
        file_put_contents("$root/$name.git/$file", $content);
    }
    $git = 'git -C ' . escapeshellarg("$root/$name.git") . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false';
    exec("$git init -q && $git add . && $git commit -qm a && $git tag 1.0.0");
}

test('nested virions are shaded transitively', function (): void {
    $remote = fixture([]);
    repository($remote, 'o/a', [
        '.poggit.yml' => "projects:\n  A:\n    type: library\n    libs:\n      - src: o/b/B\n",
        'virion.yml' => "name: A\nversion: 1.0.0\nantigen: v\\A\n",
        'src/v/A/A.php' => '<?php namespace v\A; use v\B\B; class A {}',
    ]);
    repository($remote, 'o/b', [
        'virion.yml' => "name: B\nversion: 1.0.0\nantigen: v\\B\n",
        'src/v/B/B.php' => '<?php namespace v\B; class B {}',
    ]);
    $reporter = new Reporter();
    $injector = new LibraryInjector(new VirionResolver(new Git("file://$remote"), $reporter, fixture([])), $reporter);
    $files = ['src/Main.php' => '<?php namespace p; use v\A\A;'];
    $injector->inject($files, [['src' => 'o/a/A']], ['5.0.0'], 'p\\', 'p', 'o', 'x');

    same('<?php namespace p; use p\libs\v\A\A;', $files['src/Main.php']);
    same('<?php namespace p\libs\v\A; use p\libs\v\A\libs\v\B\B; class A {}', $files['src/libs/v/A/A.php']);
    same('<?php namespace p\libs\v\A\libs\v\B; class B {}', $files['src/libs/v/A/libs/v/B/B.php']);
});
