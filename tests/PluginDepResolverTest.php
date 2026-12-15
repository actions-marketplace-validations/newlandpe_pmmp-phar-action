<?php

declare(strict_types=1);

use PharAction\Git;
use PharAction\PharWriter;
use PharAction\PluginDepResolver;
use PharAction\Reporter;

/** @param array<string, string> $files */
function depRepository(string $root, string $name, array $files, array $tags = ['1.0.0']): void
{
    foreach ($files as $file => $content) {
        @mkdir(dirname("$root/$name.git/$file"), 0777, true);
        file_put_contents("$root/$name.git/$file", $content);
    }
    $git = 'git -C ' . escapeshellarg("$root/$name.git") . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false';
    exec("$git init -q && $git add . && $git commit -qm a");
    foreach ($tags as $tag) {
        exec("$git tag " . escapeshellarg($tag));
    }
}

test('PluginDepResolver::parseInput ignores blanks and comments', function (): void {
    $parsed = PluginDepResolver::parseInput("  \n# comment\n  owner/repo  \n\n  ./deps/Plugin.phar\n");
    same(['owner/repo', './deps/Plugin.phar'], $parsed);
});

test('PluginDepResolver extracts local PHAR, directory of PHARs, and URLs', function (): void {
    $root = fixture([
        'local-dir/plugin.yml' => "name: LocalPlugin\nversion: 1.0.0\nmain: l\\Main\napi: 5.0.0\n",
        'local-dir/src/l/Main.php' => "<?php\nnamespace l;\nclass Main {}\n",
        'local-dir/vendor/autoload.php' => "<?php\n",
    ]);
    mkdir("$root/phars", 0777, true);
    PharWriter::write("$root/phars/Eco.phar", [
        'plugin.yml' => "name: EconomyAPI\nversion: 1.0.0\nmain: eco\\Main\napi: 5.0.0\n",
        'src/eco/Main.php' => "<?php\nnamespace eco;\nclass Main {}\n",
        'vendor/autoload.php' => "<?php\n",
        'resources/ignored.txt' => 'skip',
    ], ['name' => 'EconomyAPI'], '<?php __HALT_COMPILER();', false);
    PharWriter::write("$root/remote.phar", [
        'plugin.yml' => "name: RemoteDep\nversion: 1.0.0\nmain: r\\Main\napi: 5.0.0\n",
        'src/r/Main.php' => "<?php\nnamespace r;\nclass Main {}\n",
    ], ['name' => 'RemoteDep'], '<?php __HALT_COMPILER();', false);

    $resolver = new PluginDepResolver(new Git(), new Reporter(), $root, fixture([]));
    $resolved = $resolver->resolve(
        ['local-dir', 'phars', "file://$root/remote.phar"],
        $root,
        ['5.0.0']
    );

    same(['LocalPlugin', 'EconomyAPI', 'RemoteDep'], $resolved['names']);
    same(3, count($resolved['scanDirectories']));
    same(2, count($resolved['bootstrapFiles']));
    same(true, is_file($resolved['scanDirectories'][0] . '/l/Main.php'));
    same(true, is_file($resolved['scanDirectories'][1] . '/eco/Main.php'));
    same(false, is_file(dirname($resolved['scanDirectories'][1]) . '/resources/ignored.txt'));
    same(true, is_file($resolved['scanDirectories'][2] . '/r/Main.php'));
});

test('PluginDepResolver resolves GitHub repos by API tag, subproject pin, and structured config', function (): void {
    $remote = fixture([]);

    // Repo with API 4.0.0 at 4.0.0 and API 5.0.0 at 5.1.0 (plus a 6.0.0 prerelease/incompatible tag).
    $repo1 = "$remote/o/core.git";
    mkdir("$repo1/src/core", 0777, true);
    file_put_contents("$repo1/plugin.yml", "name: Core\nversion: 4.0.0\nmain: core\\Main\napi: 4.0.0\n");
    file_put_contents("$repo1/src/core/Main.php", "<?php\nnamespace core;\nclass Main {}\n");
    $git1 = 'git -C ' . escapeshellarg($repo1) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false';
    exec("$git1 init -q && $git1 add . && $git1 commit -qm v4 && $git1 tag 4.0.0");

    file_put_contents("$repo1/plugin.yml", "name: Core\nversion: 5.1.0\nmain: core\\Main\napi: 5.0.0\n");
    exec("$git1 add . && $git1 commit -qm v5 && $git1 tag 5.1.0");

    file_put_contents("$repo1/plugin.yml", "name: Core\nversion: 6.0.0\nmain: core\\Main\napi: 6.0.0\n");
    exec("$git1 add . && $git1 commit -qm v6 && $git1 tag 6.0.0");

    // Multi-project repo with subproject at pinned tag.
    depRepository($remote, 'o/suite', [
        '.poggit.yml' => "projects:\n  SubPlugin:\n    path: sub\n",
        'sub/plugin.yml' => "name: SubPlugin\nversion: 2.0.0\nmain: sub\\Main\napi: 5.0.0\n",
        'sub/src/sub/Main.php' => "<?php\nnamespace sub;\nclass Main {}\n",
    ], ['v2.0.0']);

    $root = fixture([]);
    $resolver = new PluginDepResolver(new Git("file://$remote"), new Reporter(), $root, fixture([]));
    $resolved = $resolver->resolve(
        [
            'o/core',
            'o/suite/SubPlugin@v2.0.0',
            ['src' => 'o/core', 'version' => '^5.0'],
        ],
        $root,
        ['5.3.0']
    );

    same(['Core', 'SubPlugin'], $resolved['names']);
    same(2, count($resolved['scanDirectories']));
    $corePluginYml = file_get_contents(dirname($resolved['scanDirectories'][0]) . '/plugin.yml');
    same(true, str_contains((string) $corePluginYml, 'version: 5.1.0'));
});
