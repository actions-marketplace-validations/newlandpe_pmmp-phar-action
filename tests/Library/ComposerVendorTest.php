<?php

declare(strict_types=1);

namespace Newlandpe\PharAction\Tests\Library;

use Newlandpe\PharAction\BuildException;
use Newlandpe\PharAction\Library\ComposerVendor;
use Newlandpe\PharAction\Reporting\Reporter;
use Newlandpe\PharAction\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ComposerVendorTest extends TestCase
{
    public function testDevRequirementsWithMissingExtensionsDoNotBlockInstall(): void
    {
        $root = $this->fixture([
            'runtime/composer.json' => '{"name":"t/runtime","version":"1.0.0","require":{"ext-grpc":"*"},"autoload":{"psr-4":{"R\\\\":""}}}',
            'runtime/R.php' => '<?php namespace R; class R {}',
            'server/composer.json' => '{"name":"pocketmine/pocketmine-mp","version":"5.0.0","require":{"ext-chunkutils2":"^0.3"}}',
            'plugin/composer.json' => (string) json_encode([
                'require' => ['ext-grpc' => '*', 't/runtime' => '^1.0'],
                'require-dev' => ['pocketmine/pocketmine-mp' => '^5.0'],
                'repositories' => [
                    ['packagist.org' => false],
                    ['type' => 'path', 'url' => '../runtime', 'options' => ['symlink' => false]],
                    ['type' => 'path', 'url' => '../server'],
                ],
            ]),
        ]);

        ob_start();
        $files = (new ComposerVendor(new Reporter(), $this->fixture()))->install("$root/plugin", 'demo\\');
        ob_end_clean();

        self::assertArrayHasKey('vendor/autoload.php', $files);
        self::assertArrayHasKey('vendor/t/runtime/R.php', $files);
        self::assertStringContainsString('ComposerAutoloaderInit' . md5('demo\\'), $files['vendor/autoload.php']);
    }

    /** @return array<string, array{bool}> */
    public static function lockStates(): array
    {
        return ['with lock' => [true], 'without lock' => [false]];
    }

    #[DataProvider('lockStates')]
    public function testSymlinkedRelativePathPackageIsCopiedIntoTheStage(bool $locked): void
    {
        $root = $this->fixture([
            'runtime/composer.json' => '{"name":"t/runtime","version":"1.0.0","autoload":{"psr-4":{"R\\\\":""}}}',
            'runtime/R.php' => '<?php namespace R; class R {}',
            'plugin/composer.json' => (string) json_encode([
                'require' => ['t/runtime' => '^1.0'],
                'repositories' => [
                    ['packagist.org' => false],
                    ['type' => 'path', 'url' => '../runtime', 'options' => ['symlink' => true]],
                ],
            ]),
        ]);
        if ($locked) {
            exec('composer update --no-install --no-interaction --quiet --working-dir=' . escapeshellarg("$root/plugin"), $output, $status);
            self::assertSame(0, $status);
        }

        ob_start();
        try {
            $files = (new ComposerVendor(new Reporter(), $this->fixture()))->install("$root/plugin", 'demo\\');
        } finally {
            ob_end_clean();
        }

        self::assertArrayHasKey('vendor/t/runtime/R.php', $files);
    }

    public function testSanitizedEnvStripsTokens(): void
    {
        $secrets = [
            'INPUT_TOKEN' => 'secret-input',
            'GITHUB_TOKEN' => 'secret-github',
            'GH_TOKEN' => 'secret-gh',
        ];
        $previous = [];
        foreach ($secrets as $name => $value) {
            $previous[$name] = getenv($name);
            putenv("$name=$value");
        }

        try {
            $env = ComposerVendor::sanitizedEnv();
        } finally {
            foreach ($previous as $name => $old) {
                putenv($old === false ? $name : "$name=$old");
            }
        }

        self::assertArrayNotHasKey('INPUT_TOKEN', $env);
        self::assertArrayNotHasKey('GITHUB_TOKEN', $env);
        self::assertArrayNotHasKey('GH_TOKEN', $env);
        self::assertSame('1', $env['COMPOSER_ALLOW_SUPERUSER'] ?? null);
    }

    public function testFinalizeExcludesOnlyGitMetadataAndPreservesPackageFiles(): void
    {
        $root = $this->fixture([
            'vendor/t/pkg/.git/config' => '[core]',
            'vendor/t/pkg/.gitignore' => '*.log',
            'vendor/t/pkg/.github/workflows/ci.yml' => 'name: CI',
            'vendor/t/pkg/tests/FooTest.php' => '<?php',
            'vendor/t/pkg/docs/guide.txt' => 'guide',
            'vendor/t/pkg/README.md' => '# readme',
            'vendor/t/pkg/src/Test/RuntimeHelper.php' => '<?php',
            'vendor/composer/autoload_real.php' => '<?php',
        ]);

        ob_start();
        try {
            $files = (new ComposerVendor(new Reporter(), $root))->finalize($root);
        } finally {
            ob_end_clean();
        }

        self::assertArrayHasKey('vendor/t/pkg/src/Test/RuntimeHelper.php', $files);
        self::assertArrayHasKey('vendor/t/pkg/tests/FooTest.php', $files);
        self::assertArrayHasKey('vendor/t/pkg/docs/guide.txt', $files);
        self::assertArrayHasKey('vendor/t/pkg/README.md', $files);
        self::assertArrayHasKey('vendor/composer/autoload_real.php', $files);
        self::assertArrayNotHasKey('vendor/t/pkg/.git/config', $files);
        self::assertArrayNotHasKey('vendor/t/pkg/.gitignore', $files);
        self::assertArrayNotHasKey('vendor/t/pkg/.github/workflows/ci.yml', $files);
    }

    public function testAxolotlPmCorePackageIsSkippedAndStrippedLikePocketMineMp(): void
    {
        $onlyCore = $this->fixture([
            'plugin/composer.json' => (string) json_encode([
                'require' => ['axolotl-pm/pocketmine-mp' => '^5.0'],
            ]),
        ]);

        self::assertSame([], (new ComposerVendor(new Reporter(), $this->fixture()))->install("$onlyCore/plugin", 'demo\\'));

        $withRuntime = $this->fixture([
            'runtime/composer.json' => '{"name":"t/runtime","version":"1.0.0","autoload":{"psr-4":{"R\\\\":""}}}',
            'runtime/R.php' => '<?php namespace R; class R {}',
            'server/composer.json' => '{"name":"axolotl-pm/pocketmine-mp","version":"5.53.0","require":{"ext-chunkutils2":"^0.3"}}',
            'plugin/composer.json' => (string) json_encode([
                'require' => ['axolotl-pm/pocketmine-mp' => '^5.0', 't/runtime' => '^1.0'],
                'repositories' => [
                    ['packagist.org' => false],
                    ['type' => 'path', 'url' => '../runtime', 'options' => ['symlink' => false]],
                    ['type' => 'path', 'url' => '../server'],
                ],
            ]),
        ]);

        ob_start();
        try {
            $files = (new ComposerVendor(new Reporter(), $this->fixture()))->install("$withRuntime/plugin", 'demo\\');
        } finally {
            ob_end_clean();
        }

        self::assertArrayHasKey('vendor/autoload.php', $files);
        self::assertArrayHasKey('vendor/t/runtime/R.php', $files);
        self::assertArrayNotHasKey('vendor/axolotl-pm/pocketmine-mp/composer.json', $files);
    }

    public function testAltayCorePackageIsSkippedAndStrippedLikePocketMineMp(): void
    {
        $onlyCore = $this->fixture([
            'plugin/composer.json' => (string) json_encode([
                'require' => ['altayofficial/altay' => '^5.0'],
            ]),
        ]);

        self::assertSame([], (new ComposerVendor(new Reporter(), $this->fixture()))->install("$onlyCore/plugin", 'demo\\'));

        $withRuntime = $this->fixture([
            'runtime/composer.json' => '{"name":"t/runtime","version":"1.0.0","autoload":{"psr-4":{"R\\\\":""}}}',
            'runtime/R.php' => '<?php namespace R; class R {}',
            'server/composer.json' => '{"name":"altayofficial/altay","version":"5.46.1","require":{"ext-chunkutils2":"^0.3"}}',
            'plugin/composer.json' => (string) json_encode([
                'require' => ['altayofficial/altay' => '^5.0', 't/runtime' => '^1.0'],
                'repositories' => [
                    ['packagist.org' => false],
                    ['type' => 'path', 'url' => '../runtime', 'options' => ['symlink' => false]],
                    ['type' => 'path', 'url' => '../server'],
                ],
            ]),
        ]);

        ob_start();
        try {
            $files = (new ComposerVendor(new Reporter(), $this->fixture()))->install("$withRuntime/plugin", 'demo\\');
        } finally {
            ob_end_clean();
        }

        self::assertArrayHasKey('vendor/autoload.php', $files);
        self::assertArrayHasKey('vendor/t/runtime/R.php', $files);
        self::assertArrayNotHasKey('vendor/altayofficial/altay/composer.json', $files);
    }

    public function testVirionsAreFoundOnlyThroughAChainOfVirions(): void
    {
        $virion = static fn (string $namespace): array => ['virion' => ['spec' => '3.1', 'namespace-root' => $namespace]];
        $stage = $this->fixture([
            'composer.json' => (string) json_encode(['require' => ['t/a' => '^1.0', 't/plain' => '^1.0']]),
            'vendor/composer/installed.json' => (string) json_encode(['packages' => [
                ['name' => 't/a', 'install-path' => '../t/a', 'extra' => $virion('T\\A'), 'require' => ['t/b' => '*']],
                ['name' => 't/b', 'install-path' => '../t/b', 'extra' => $virion('T\\B')],
                ['name' => 't/plain', 'install-path' => '../t/plain', 'require' => ['t/hidden' => '*']],
                ['name' => 't/hidden', 'install-path' => '../t/hidden', 'extra' => $virion('T\\Hidden')],
            ]]),
        ]);

        $virions = (new ComposerVendor(new Reporter(), $this->fixture()))->virions($stage);

        self::assertSame(['t/a', 't/b'], array_keys($virions));
        self::assertSame('T\\A', $virions['t/a']['namespace']);
    }

    public function testServerDependenciesAreStrippedFromTheLock(): void
    {
        $root = $this->fixture([
            'runtime/composer.json' => '{"name":"t/runtime","version":"1.0.0","autoload":{"psr-4":{"R\\\\":""}}}',
            'runtime/R.php' => '<?php namespace R; class R {}',
            'server/composer.json' => '{"name":"pocketmine/pocketmine-mp","version":"5.0.0","require":{"t/serveronly":"*"}}',
            'serveronly/composer.json' => '{"name":"t/serveronly","version":"1.0.0"}',
            'plugin/composer.json' => (string) json_encode([
                'require' => ['pocketmine/pocketmine-mp' => '^5.0', 't/runtime' => '^1.0'],
                'repositories' => [
                    ['packagist.org' => false],
                    ['type' => 'path', 'url' => '../runtime'],
                    ['type' => 'path', 'url' => '../server'],
                    ['type' => 'path', 'url' => '../serveronly'],
                ],
            ]),
        ]);
        exec('composer update --no-install --no-interaction --quiet --working-dir=' . escapeshellarg("$root/plugin"), $output, $status);
        self::assertSame(0, $status);

        $vendor = new ComposerVendor(new Reporter(), $this->fixture());
        ob_start();
        try {
            $stage = $vendor->prepare("$root/plugin", 'demo\\');
            self::assertNotNull($stage);
            $files = $vendor->finalize($stage);
        } finally {
            ob_end_clean();
        }

        $lock = json_decode((string) file_get_contents("$stage/composer.lock"), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['t/runtime'], array_column($lock['packages'], 'name'));
        self::assertArrayHasKey('vendor/t/runtime/R.php', $files);
        self::assertArrayNotHasKey('vendor/t/serveronly/composer.json', $files);
    }

    public function testInvalidLockIsRejected(): void
    {
        $root = $this->fixture([
            'composer.json' => '{"require":{"t/runtime":"^1.0"}}',
            'composer.lock' => 'not json',
        ]);

        $this->expectException(BuildException::class);
        $this->expectExceptionMessage('composer.lock is not a valid JSON object');
        (new ComposerVendor(new Reporter(), $this->fixture()))->prepare($root, 'demo\\');
    }

    public function testNoInstalledPackagesMeansNoVirions(): void
    {
        self::assertSame([], (new ComposerVendor(new Reporter(), $this->fixture()))->virions($this->fixture()));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function unsupportedVirions(): array
    {
        return [
            'no namespace root' => [['extra' => ['virion' => ['spec' => '3.1']]], 'namespace-root'],
            'autoload.files' => [
                ['extra' => ['virion' => ['namespace-root' => 'T\\A']], 'autoload' => ['files' => ['f.php']]],
                'autoload.files',
            ],
        ];
    }

    /** @param array<string, mixed> $package */
    #[DataProvider('unsupportedVirions')]
    public function testUnsupportedVirionIsRejected(array $package, string $message): void
    {
        $stage = $this->fixture([
            'composer.json' => '{"require":{"t/a":"^1.0"}}',
            'vendor/composer/installed.json' => (string) json_encode(['packages' => [
                ['name' => 't/a', 'install-path' => '../t/a'] + $package,
            ]]),
        ]);

        $this->expectException(BuildException::class);
        $this->expectExceptionMessage($message);
        (new ComposerVendor(new Reporter(), $this->fixture()))->virions($stage);
    }
}
