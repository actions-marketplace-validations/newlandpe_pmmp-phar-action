<?php

declare(strict_types=1);

namespace Newlandpe\PharAction\Tests\Library;

use Newlandpe\PharAction\BuildException;
use Newlandpe\PharAction\Support\Git;
use Newlandpe\PharAction\Library\ComposerVendor;
use Newlandpe\PharAction\Library\LibraryInjector;
use Newlandpe\PharAction\Library\VirionResolver;
use Newlandpe\PharAction\Reporting\Reporter;
use Newlandpe\PharAction\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ComposerVirionTest extends TestCase
{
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

        ob_start();
        try {
            $files = (new ComposerVendor(new Reporter(), $this->fixture()))->install("$root/plugin", 'demo\\');
        } finally {
            ob_end_clean();
        }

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

    public function testSourcesAreShadedRelativeToTheSourcePrefix(): void
    {
        $directory = $this->fixture([
            'composer.json' => '{"autoload":{"psr-4":{"T\\\\A\\\\":"src"}}}',
            'src/A.php' => "<?php\nnamespace T\\A;\nclass A {}",
            'src/Other.php' => "<?php\nnamespace Other;\nclass Other {}",
        ]);
        $reporter = new Reporter();
        $files = [];

        ob_start();
        try {
            $this->injector($reporter)->injectComposer($files, $this->virion($directory), 'demo\\', 'demo');
        } finally {
            ob_end_clean();
        }

        self::assertCount(1, $files);
        self::assertStringEndsWith('/T/A/A.php', (string) array_key_first($files));
        self::assertStringStartsNotWith('src/demo/', (string) array_key_first($files));
        self::assertStringContainsString('outside the namespace root', implode("\n", $reporter->warnings()));
    }

    public function testVirionCannotOverwriteAFile(): void
    {
        $virion = $this->virion($this->fixture([
            'composer.json' => '{"autoload":{"psr-4":{"T\\\\A\\\\":"src"}}}',
            'src/A.php' => "<?php\nnamespace T\\A;\nclass A {}",
        ]));
        $files = [];
        $this->injector(new Reporter())->injectComposer($files, $virion, 'demo\\', '');

        $this->expectException(BuildException::class);
        $this->expectExceptionMessage('would overwrite');
        $this->injector(new Reporter())->injectComposer($files, $virion, 'demo\\', '');
    }

    public function testAutoloadFileOutsideThePackageIsRejected(): void
    {
        $root = $this->fixture([
            'pkg/composer.json' => '{"autoload":{"classmap":["../outside.php"]}}',
            'outside.php' => '<?php',
        ]);
        $files = [];

        $this->expectException(BuildException::class);
        $this->expectExceptionMessage('points outside the package');
        $this->injector(new Reporter())->injectComposer($files, $this->virion("$root/pkg"), 'demo\\', '');
    }

    private function injector(Reporter $reporter): LibraryInjector
    {
        $resolver = new VirionResolver(new Git('file:///unused'), $reporter, $this->fixture());
        return new LibraryInjector($resolver, $reporter);
    }

    /** @return array<string, array{directory: string, namespace: string}> */
    private function virion(string $directory): array
    {
        return ['t/a' => ['directory' => $directory, 'namespace' => 'T\\A']];
    }
}
