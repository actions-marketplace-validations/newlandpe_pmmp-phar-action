<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Library;

use ChernegaSergiy\PharAction\Library\ComposerVendor;
use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Tests\TestCase;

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
}
