<?php

declare(strict_types=1);

use PharAction\BuildException;
use PharAction\Git;
use PharAction\PharWriter;
use PharAction\PmmpResolver;
use PharAction\Reporter;

test('local PHAR and directory overrides are resolved directly', function (): void {
    $root = fixture([
        'pmmp-dir/vendor/autoload.php' => "<?php\n",
    ]);
    $phar = "$root/PocketMine-MP.phar";
    PharWriter::write($phar, ['vendor/autoload.php' => "<?php\n"], ['name' => 'PocketMine-MP'], '<?php __HALT_COMPILER();', false);

    $resolver = new PmmpResolver(new Git(), new Reporter(), fixture([]));
    same(realpath($phar), $resolver->resolve(['5.0.0'], $phar));
    same("phar://" . realpath($phar) . "/vendor/autoload.php", PmmpResolver::autoloadFile((string) realpath($phar)));

    same(realpath("$root/pmmp-dir"), $resolver->resolve(['5.0.0'], "$root/pmmp-dir"));
    same(realpath("$root/pmmp-dir") . '/vendor/autoload.php', PmmpResolver::autoloadFile((string) realpath("$root/pmmp-dir")));
});

test('latest compatible PocketMine-MP PHAR is downloaded and cached', function (): void {
    $remote = fixture([]);
    $repoDir = "$remote/pmmp/PocketMine-MP.git";
    mkdir($repoDir, 0777, true);
    file_put_contents("$repoDir/README.md", 'pmmp');
    $git = 'git -C ' . escapeshellarg($repoDir) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false';
    exec("$git init -q && $git add . && $git commit -qm a");
    foreach (['4.23.0', '5.0.0', '5.24.0', '5.25.0-ALPHA1', '5.26.0'] as $tag) {
        exec("$git tag " . escapeshellarg($tag));
    }

    $downloads = fixture([]);
    foreach (['4.23.0', '5.24.0'] as $tag) {
        $assetDir = "$downloads/pmmp/PocketMine-MP/releases/download/$tag";
        mkdir($assetDir, 0777, true);
        PharWriter::write(
            "$assetDir/PocketMine-MP.phar",
            ['vendor/autoload.php' => "<?php // $tag\n"],
            ['name' => 'PocketMine-MP'],
            '<?php __HALT_COMPILER();',
            false
        );
    }

    $cache = fixture([]);
    $resolver = new PmmpResolver(
        new Git("file://$remote"),
        new Reporter(),
        $cache,
        downloadBaseUrl: "file://$downloads"
    );

    // 5.26.0 has no asset, 5.25.0-ALPHA1 is prerelease -> resolves to 5.24.0.
    $phar5 = $resolver->resolve(['4.0.0', '5.0.0']);
    same("$cache/PocketMine-MP-5.24.0.phar", $phar5);
    same(true, str_contains((string) file_get_contents(PmmpResolver::autoloadFile($phar5)), '5.24.0'));

    // Cached file is reused even if the remote asset is removed.
    unlink("$downloads/pmmp/PocketMine-MP/releases/download/5.24.0/PocketMine-MP.phar");
    same($phar5, $resolver->resolve(['5.0.0']));

    // API 4.0.0 resolves to 4.23.0.
    $phar4 = $resolver->resolve(['4.0.0']);
    same("$cache/PocketMine-MP-4.23.0.phar", $phar4);
});

test('invalid PocketMine-MP version override is rejected', function (): void {
    $resolver = new PmmpResolver(new Git(), new Reporter(), fixture([]));
    $rejected = false;
    try {
        $resolver->resolve(['5.0.0'], '../evil');
    } catch (BuildException) {
        $rejected = true;
    }
    same(true, $rejected);
});

test('cacheKey reflects resolved tags and skips local overrides', function (): void {
    $remote = fixture([]);
    $repoDir = "$remote/pmmp/PocketMine-MP.git";
    mkdir($repoDir, 0777, true);
    file_put_contents("$repoDir/README.md", 'pmmp');
    $git = 'git -C ' . escapeshellarg($repoDir) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false';
    exec("$git init -q && $git add . && $git commit -qm a");
    foreach (['4.23.0', '5.0.0', '5.24.0', '5.25.0-ALPHA1', '5.26.0'] as $tag) {
        exec("$git tag " . escapeshellarg($tag));
    }

    $local = fixture(['pmmp-dir/vendor/autoload.php' => "<?php\n"]);
    $localPhar = "$local/PocketMine-MP.phar";
    PharWriter::write($localPhar, ['vendor/autoload.php' => "<?php\n"], ['name' => 'PocketMine-MP'], '<?php __HALT_COMPILER();', false);

    $resolver = new PmmpResolver(new Git("file://$remote"), new Reporter(), fixture([]));
    same(null, $resolver->cacheKey([]));
    same(null, $resolver->cacheKey([['5.0.0']], $localPhar));
    same(null, $resolver->cacheKey([['5.0.0']], "$local/pmmp-dir"));
    same('pmmp-phar-v1-5.24.0', $resolver->cacheKey([['5.0.0']], 'v5.24.0'));
    same('pmmp-phar-v1-4.23.0_5.26.0', $resolver->cacheKey([['5.0.0'], ['4.0.0']]));
});

test('corrupted cached PHAR is replaced by a fresh download', function (): void {
    $remote = fixture([]);
    $repoDir = "$remote/pmmp/PocketMine-MP.git";
    mkdir($repoDir, 0777, true);
    file_put_contents("$repoDir/README.md", 'pmmp');
    $git = 'git -C ' . escapeshellarg($repoDir) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false';
    exec("$git init -q && $git add . && $git commit -qm a && $git tag 5.24.0");

    $downloads = fixture([]);
    $assetDir = "$downloads/pmmp/PocketMine-MP/releases/download/5.24.0";
    mkdir($assetDir, 0777, true);
    PharWriter::write(
        "$assetDir/PocketMine-MP.phar",
        ['vendor/autoload.php' => "<?php // fresh\n"],
        ['name' => 'PocketMine-MP'],
        '<?php __HALT_COMPILER();',
        false
    );

    $cache = fixture([]);
    file_put_contents("$cache/PocketMine-MP-5.24.0.phar", 'not a phar');

    $resolver = new PmmpResolver(
        new Git("file://$remote"),
        new Reporter(),
        $cache,
        downloadBaseUrl: "file://$downloads"
    );
    $resolved = $resolver->resolve(['5.0.0']);
    same("$cache/PocketMine-MP-5.24.0.phar", $resolved);
    same(true, str_contains((string) file_get_contents(PmmpResolver::autoloadFile($resolved)), 'fresh'));
});
