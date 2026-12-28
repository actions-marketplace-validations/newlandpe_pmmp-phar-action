<?php

declare(strict_types=1);

namespace Newlandpe\PharAction\Tests\Analysis;

use Newlandpe\PharAction\Analysis\PmmpResolver;
use Newlandpe\PharAction\BuildException;
use Newlandpe\PharAction\Phar\PharWriter;
use Newlandpe\PharAction\Reporting\Reporter;
use Newlandpe\PharAction\Support\Git;
use Newlandpe\PharAction\Tests\TestCase;

final class PmmpResolverTest extends TestCase
{
    public function testLocalPharAndDirectoryOverridesAreResolvedDirectly(): void
    {
        $root = $this->fixture([
            'pmmp-dir/vendor/autoload.php' => "<?php\n",
        ]);
        $phar = "$root/PocketMine-MP.phar";
        PharWriter::write($phar, ['vendor/autoload.php' => "<?php\n"], ['name' => 'PocketMine-MP'], '<?php __HALT_COMPILER();', false);

        $resolver = new PmmpResolver(new Git(), new Reporter(), $this->fixture());
        self::assertSame(realpath($phar), $resolver->resolve(['5.0.0'], $phar));
        self::assertSame('phar://' . realpath($phar) . '/vendor/autoload.php', PmmpResolver::autoloadFile((string) realpath($phar)));

        self::assertSame(realpath("$root/pmmp-dir"), $resolver->resolve(['5.0.0'], "$root/pmmp-dir"));
        self::assertSame(realpath("$root/pmmp-dir") . '/vendor/autoload.php', PmmpResolver::autoloadFile((string) realpath("$root/pmmp-dir")));
    }

    public function testLatestCompatiblePocketMineMpPharIsDownloadedAndCached(): void
    {
        $remote = $this->fixture();
        $this->gitRepository(
            $remote,
            'pmmp/PocketMine-MP',
            ['README.md' => 'pmmp'],
            ['4.23.0', '5.0.0', '5.24.0', '5.25.0-ALPHA1', '5.26.0']
        );

        $downloads = $this->fixture();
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

        $cache = $this->fixture();
        $resolver = new PmmpResolver(
            new Git("file://$remote"),
            new Reporter(),
            $cache,
            downloadBaseUrl: "file://$downloads"
        );

        ob_start();
        // 5.26.0 has no asset, 5.25.0-ALPHA1 is prerelease -> resolves to 5.24.0.
        $phar5 = $resolver->resolve(['4.0.0', '5.0.0']);
        self::assertSame("$cache/PocketMine-MP-5.24.0.phar", $phar5);
        self::assertStringContainsString('5.24.0', (string) file_get_contents(PmmpResolver::autoloadFile($phar5)));

        // Cached file is reused even if the remote asset is removed.
        unlink("$downloads/pmmp/PocketMine-MP/releases/download/5.24.0/PocketMine-MP.phar");
        self::assertSame($phar5, $resolver->resolve(['5.0.0']));

        // API 4.0.0 resolves to 4.23.0.
        $phar4 = $resolver->resolve(['4.0.0']);
        ob_end_clean();

        self::assertSame("$cache/PocketMine-MP-4.23.0.phar", $phar4);
    }

    public function testInvalidPocketMineMpVersionOverrideIsRejected(): void
    {
        $resolver = new PmmpResolver(new Git(), new Reporter(), $this->fixture());
        $this->expectException(BuildException::class);
        $resolver->resolve(['5.0.0'], '../evil');
    }

    public function testCacheKeyReflectsResolvedTagsAndSkipsLocalOverrides(): void
    {
        $remote = $this->fixture();
        $this->gitRepository(
            $remote,
            'pmmp/PocketMine-MP',
            ['README.md' => 'pmmp'],
            ['4.23.0', '5.0.0', '5.24.0', '5.25.0-ALPHA1', '5.26.0']
        );

        $local = $this->fixture(['pmmp-dir/vendor/autoload.php' => "<?php\n"]);
        $localPhar = "$local/PocketMine-MP.phar";
        PharWriter::write($localPhar, ['vendor/autoload.php' => "<?php\n"], ['name' => 'PocketMine-MP'], '<?php __HALT_COMPILER();', false);

        $resolver = new PmmpResolver(new Git("file://$remote"), new Reporter(), $this->fixture());
        self::assertNull($resolver->cacheKey([]));
        self::assertNull($resolver->cacheKey([['5.0.0']], $localPhar));
        self::assertNull($resolver->cacheKey([['5.0.0']], "$local/pmmp-dir"));
        self::assertSame('pmmp-phar-v1-5.24.0', $resolver->cacheKey([['5.0.0']], 'v5.24.0'));
        self::assertSame('pmmp-phar-v1-4.23.0_5.26.0', $resolver->cacheKey([['5.0.0'], ['4.0.0']]));
    }

    public function testCorruptedCachedPharIsReplacedByFreshDownload(): void
    {
        $remote = $this->fixture();
        $this->gitRepository($remote, 'pmmp/PocketMine-MP', ['README.md' => 'pmmp'], ['5.24.0']);

        $downloads = $this->fixture();
        $assetDir = "$downloads/pmmp/PocketMine-MP/releases/download/5.24.0";
        mkdir($assetDir, 0777, true);
        PharWriter::write(
            "$assetDir/PocketMine-MP.phar",
            ['vendor/autoload.php' => "<?php // fresh\n"],
            ['name' => 'PocketMine-MP'],
            '<?php __HALT_COMPILER();',
            false
        );

        $cache = $this->fixture();
        file_put_contents("$cache/PocketMine-MP-5.24.0.phar", 'not a phar');

        $resolver = new PmmpResolver(
            new Git("file://$remote"),
            new Reporter(),
            $cache,
            downloadBaseUrl: "file://$downloads"
        );
        ob_start();
        $resolved = $resolver->resolve(['5.0.0']);
        ob_end_clean();

        self::assertSame("$cache/PocketMine-MP-5.24.0.phar", $resolved);
        self::assertStringContainsString('fresh', (string) file_get_contents(PmmpResolver::autoloadFile($resolved)));
    }

    public function testTamperedSignatureCachedPharIsReplacedByFreshDownload(): void
    {
        $remote = $this->fixture();
        $this->gitRepository($remote, 'pmmp/PocketMine-MP', ['README.md' => 'pmmp'], ['5.24.0']);

        $downloads = $this->fixture();
        $assetDir = "$downloads/pmmp/PocketMine-MP/releases/download/5.24.0";
        mkdir($assetDir, 0777, true);
        PharWriter::write(
            "$assetDir/PocketMine-MP.phar",
            ['vendor/autoload.php' => "<?php // fresh-signed\n"],
            ['name' => 'PocketMine-MP'],
            '<?php __HALT_COMPILER();',
            false
        );

        $cache = $this->fixture();
        $cachedPath = "$cache/PocketMine-MP-5.24.0.phar";
        $raw = (string) file_get_contents("$assetDir/PocketMine-MP.phar");
        // Flip a byte inside the trailing SHA-256 signature (before the 8-byte signature footer).
        $pos = strlen($raw) - 12;
        $raw[$pos] = chr(ord($raw[$pos]) ^ 0xff);
        file_put_contents($cachedPath, $raw);

        $resolver = new PmmpResolver(
            new Git("file://$remote"),
            new Reporter(),
            $cache,
            downloadBaseUrl: "file://$downloads"
        );
        ob_start();
        try {
            $resolved = $resolver->resolve(['5.0.0']);
        } finally {
            ob_end_clean();
        }

        self::assertSame($cachedPath, $resolved);
        self::assertStringContainsString('fresh-signed', (string) file_get_contents(PmmpResolver::autoloadFile($resolved)));
    }

    public function testPmmpCacheKeyScriptEmitsCacheKeyOrSkipForDisabledAndLocalBuilds(): void
    {
        $runHelper = function (string $workspace, array $extraEnv): string {
            $outputFile = $this->fixture() . '/github_output';
            $env = array_merge(getenv(), [
                'GITHUB_WORKSPACE' => $workspace,
                'GITHUB_OUTPUT' => $outputFile,
                'INPUT_PATH' => '',
                'INPUT_PROJECT' => '',
                'INPUT_TOKEN' => '',
                'INPUT_PMMP_VERSION' => '',
            ], $extraEnv);
            $process = proc_open(
                [PHP_BINARY, dirname(__DIR__, 2) . '/bin/pmmp-cache-key.php'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $workspace,
                $env
            );
            self::assertIsResource($process);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process));
            return (string) file_get_contents($outputFile);
        };

        $pluginRoot = $this->fixture([
            'plugin.yml' => "name: Demo\nversion: 1.0.0\nmain: demo\\Main\napi: 5.0.0\n",
        ]);
        self::assertSame("skip=false\nkey=pmmp-phar-v1-5.24.0\n", $runHelper($pluginRoot, ['INPUT_PMMP_VERSION' => 'v5.24.0']));

        $disabledRoot = $this->fixture([
            '.poggit.yml' => "projects:\n  Demo:\n    path: ''\n    lint:\n      phpstan: false\n",
            'plugin.yml' => "name: Demo\nversion: 1.0.0\nmain: demo\\Main\napi: 5.0.0\n",
        ]);
        self::assertSame("skip=true\nkey=\n", $runHelper($disabledRoot, ['INPUT_PMMP_VERSION' => 'v5.24.0']));

        $localPhar = "$pluginRoot/local.phar";
        PharWriter::write($localPhar, ['vendor/autoload.php' => "<?php\n"], ['name' => 'PocketMine-MP'], '<?php __HALT_COMPILER();', false);
        self::assertSame("skip=true\nkey=\n", $runHelper($pluginRoot, ['INPUT_PMMP_VERSION' => $localPhar]));

        self::assertSame(
            "skip=false\nkey=pmmp-phar-v1-axolotl-pm-pocketmine-mp-5.53.0\n",
            $runHelper($pluginRoot, ['INPUT_PMMP_REPO' => 'axolotl-pm', 'INPUT_PMMP_VERSION' => '5.53.0'])
        );
    }

    public function testAltayRepositoryDownloadsItsOwnAssetName(): void
    {
        $remote = $this->fixture();
        $this->gitRepository($remote, 'altayofficial/Altay', ['README.md' => 'altay'], ['5.46.1', 'nightly']);

        $downloads = $this->fixture();
        $assetDir = "$downloads/altayofficial/Altay/releases/download/5.46.1";
        mkdir($assetDir, 0777, true);
        PharWriter::write(
            "$assetDir/Altay.phar",
            ['vendor/autoload.php' => "<?php\n"],
            ['name' => 'Altay'],
            '<?php __HALT_COMPILER();',
            false
        );

        $cache = $this->fixture();
        $resolver = new PmmpResolver(
            new Git("file://$remote"),
            new Reporter(),
            $cache,
            repository: 'altay',
            downloadBaseUrl: "file://$downloads"
        );

        ob_start();
        try {
            $path = $resolver->resolve(['5.0.0']);
        } finally {
            ob_end_clean();
        }

        self::assertSame("$cache/altayofficial-altay-5.46.1.phar", $path);
        self::assertSame('altayofficial/Altay@5.46.1 (downloaded)', $resolver->lastLabel());
    }

    public function testRepositoryAliasesAndValidation(): void
    {
        self::assertSame('pmmp/PocketMine-MP', PmmpResolver::normalizeRepository(''));
        self::assertSame('pmmp/PocketMine-MP', PmmpResolver::normalizeRepository('pmmp'));
        self::assertSame('pmmp/PocketMine-MP', PmmpResolver::normalizeRepository('pocketmine'));
        self::assertSame('axolotl-pm/PocketMine-MP', PmmpResolver::normalizeRepository('axolotl'));
        self::assertSame('axolotl-pm/PocketMine-MP', PmmpResolver::normalizeRepository('axolotl-pm'));
        self::assertSame('axolotl-pm/PocketMine-MP', PmmpResolver::normalizeRepository('axolotl-pm/PocketMine-MP'));
        self::assertSame('altayofficial/Altay', PmmpResolver::normalizeRepository('altay'));
        self::assertSame('org/CustomFork', PmmpResolver::normalizeRepository('org/CustomFork'));

        foreach (['../evil', 'invalid-repo'] as $invalid) {
            try {
                PmmpResolver::normalizeRepository($invalid);
                self::fail("Expected BuildException for repository '$invalid'");
            } catch (BuildException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testAxolotlPmRepositoryIsolatesCacheFilesKeysAndLabels(): void
    {
        $remote = $this->fixture();
        $this->gitRepository($remote, 'pmmp/PocketMine-MP', ['README.md' => 'pmmp'], ['5.53.0']);
        $this->gitRepository($remote, 'axolotl-pm/PocketMine-MP', ['README.md' => 'axolotl'], ['5.53.0']);

        $downloads = $this->fixture();
        foreach (['pmmp/PocketMine-MP' => 'pmmp-core', 'axolotl-pm/PocketMine-MP' => 'axolotl-core'] as $repo => $marker) {
            $assetDir = "$downloads/$repo/releases/download/5.53.0";
            mkdir($assetDir, 0777, true);
            PharWriter::write(
                "$assetDir/PocketMine-MP.phar",
                ['vendor/autoload.php' => "<?php // $marker\n"],
                ['name' => 'PocketMine-MP'],
                '<?php __HALT_COMPILER();',
                false
            );
        }

        $cache = $this->fixture();
        $pmmpResolver = new PmmpResolver(
            new Git("file://$remote"),
            new Reporter(),
            $cache,
            repository: 'pmmp',
            downloadBaseUrl: "file://$downloads"
        );
        $axolotlResolver = new PmmpResolver(
            new Git("file://$remote"),
            new Reporter(),
            $cache,
            repository: 'axolotl-pm',
            downloadBaseUrl: "file://$downloads"
        );

        ob_start();
        try {
            $pmmpPhar = $pmmpResolver->resolve(['5.0.0']);
            self::assertSame("$cache/PocketMine-MP-5.53.0.phar", $pmmpPhar);
            self::assertSame('pmmp-phar-v1-5.53.0', $pmmpResolver->cacheKey([['5.0.0']]));
            self::assertSame('5.53.0 (downloaded)', $pmmpResolver->lastLabel());

            $axolotlPhar = $axolotlResolver->resolve(['5.0.0']);
            self::assertSame("$cache/axolotl-pm-pocketmine-mp-5.53.0.phar", $axolotlPhar);
            self::assertSame('pmmp-phar-v1-axolotl-pm-pocketmine-mp-5.53.0', $axolotlResolver->cacheKey([['5.0.0']]));
            self::assertSame('axolotl-pm/PocketMine-MP@5.53.0 (downloaded)', $axolotlResolver->lastLabel());
            self::assertStringContainsString('axolotl-core', (string) file_get_contents(PmmpResolver::autoloadFile($axolotlPhar)));

            unlink("$downloads/axolotl-pm/PocketMine-MP/releases/download/5.53.0/PocketMine-MP.phar");
            self::assertSame($axolotlPhar, $axolotlResolver->resolve(['5.0.0']));
            self::assertSame('axolotl-pm/PocketMine-MP@5.53.0 (cached)', $axolotlResolver->lastLabel());
        } finally {
            ob_end_clean();
        }
    }
}
