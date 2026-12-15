<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Analysis;

use ChernegaSergiy\PharAction\Analysis\PluginDepResolver;
use ChernegaSergiy\PharAction\Phar\PharWriter;
use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Support\Git;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class PluginDepResolverTest extends TestCase
{
    public function testParseInputIgnoresBlanksAndComments(): void
    {
        $parsed = PluginDepResolver::parseInput("  \n# comment\n  owner/repo  \n\n  ./deps/Plugin.phar\n");
        self::assertSame(['owner/repo', './deps/Plugin.phar'], $parsed);
    }

    public function testExtractsLocalPharDirectoryOfPharsAndUrls(): void
    {
        $root = $this->fixture([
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

        $resolver = new PluginDepResolver(new Git(), new Reporter(), $root, $this->fixture());
        $resolved = $resolver->resolve(
            ['local-dir', 'phars', "file://$root/remote.phar"],
            $root,
            ['5.0.0']
        );

        self::assertSame(['LocalPlugin', 'EconomyAPI', 'RemoteDep'], $resolved['names']);
        self::assertCount(3, $resolved['scanDirectories']);
        self::assertCount(2, $resolved['bootstrapFiles']);
        self::assertFileExists($resolved['scanDirectories'][0] . '/l/Main.php');
        self::assertFileExists($resolved['scanDirectories'][1] . '/eco/Main.php');
        self::assertFileDoesNotExist(dirname($resolved['scanDirectories'][1]) . '/resources/ignored.txt');
        self::assertFileExists($resolved['scanDirectories'][2] . '/r/Main.php');
    }

    public function testResolvesGitHubReposByApiTagSubprojectPinAndStructuredConfig(): void
    {
        $remote = $this->fixture();

        $repo1 = $this->gitRepository($remote, 'o/core', [
            'plugin.yml' => "name: Core\nversion: 4.0.0\nmain: core\\Main\napi: 4.0.0\n",
            'src/core/Main.php' => "<?php\nnamespace core;\nclass Main {}\n",
        ], ['4.0.0']);
        $git1 = 'git -C ' . escapeshellarg($repo1) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false';
        file_put_contents("$repo1/plugin.yml", "name: Core\nversion: 5.1.0\nmain: core\\Main\napi: 5.0.0\n");
        exec("$git1 add . && $git1 commit -qm v5 && $git1 tag 5.1.0");
        file_put_contents("$repo1/plugin.yml", "name: Core\nversion: 6.0.0\nmain: core\\Main\napi: 6.0.0\n");
        exec("$git1 add . && $git1 commit -qm v6 && $git1 tag 6.0.0");

        $this->gitRepository($remote, 'o/suite', [
            '.poggit.yml' => "projects:\n  SubPlugin:\n    path: sub\n",
            'sub/plugin.yml' => "name: SubPlugin\nversion: 2.0.0\nmain: sub\\Main\napi: 5.0.0\n",
            'sub/src/sub/Main.php' => "<?php\nnamespace sub;\nclass Main {}\n",
        ], ['v2.0.0']);

        $root = $this->fixture();
        $resolver = new PluginDepResolver(new Git("file://$remote"), new Reporter(), $root, $this->fixture());
        ob_start();
        $resolved = $resolver->resolve(
            [
                'o/core',
                'o/suite/SubPlugin@v2.0.0',
                ['src' => 'o/core', 'version' => '^5.0'],
            ],
            $root,
            ['5.3.0']
        );
        ob_end_clean();

        self::assertSame(['Core', 'SubPlugin'], $resolved['names']);
        self::assertCount(2, $resolved['scanDirectories']);
        self::assertStringContainsString('version: 5.1.0', (string) file_get_contents(dirname($resolved['scanDirectories'][0]) . '/plugin.yml'));
    }
}
