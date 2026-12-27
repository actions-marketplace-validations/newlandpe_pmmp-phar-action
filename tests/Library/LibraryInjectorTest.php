<?php

declare(strict_types=1);

namespace Newlandpe\PharAction\Tests\Library;

use Newlandpe\PharAction\BuildException;
use Newlandpe\PharAction\Library\LibraryInjector;
use Newlandpe\PharAction\Library\VirionResolver;
use Newlandpe\PharAction\Reporting\Reporter;
use Newlandpe\PharAction\Support\Git;
use Newlandpe\PharAction\Tests\TestCase;

final class LibraryInjectorTest extends TestCase
{
    public function testNestedVirionsAreShadedTransitively(): void
    {
        $remote = $this->fixture();
        $this->gitRepository($remote, 'o/a', [
            '.poggit.yml' => "projects:\n  A:\n    type: library\n    libs:\n      - src: o/b/B\n",
            'virion.yml' => "name: A\nversion: 1.0.0\nantigen: v\\A\n",
            'src/v/A/A.php' => '<?php namespace v\A; use v\B\B; class A {}',
        ]);
        $this->gitRepository($remote, 'o/b', [
            'virion.yml' => "name: B\nversion: 1.0.0\nantigen: v\\B\n",
            'src/v/B/B.php' => '<?php namespace v\B; class B {}',
        ]);

        $reporter = new Reporter();
        $injector = new LibraryInjector(new VirionResolver(new Git("file://$remote"), $reporter, $this->fixture()), $reporter);
        $files = ['src/Main.php' => '<?php namespace p; use v\A\A;'];
        ob_start();
        $injector->inject($files, [['src' => 'o/a/A']], ['5.0.0'], 'p\\', 'p', 'o', 'x');
        ob_end_clean();

        self::assertSame('<?php namespace p; use p\libs\v\A\A;', $files['src/Main.php']);
        self::assertSame('<?php namespace p\libs\v\A; use p\libs\v\A\libs\v\B\B; class A {}', $files['src/libs/v/A/A.php']);
        self::assertSame('<?php namespace p\libs\v\A\libs\v\B; class B {}', $files['src/libs/v/A/libs/v/B/B.php']);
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
        self::assertSame(['src/libs/T/A/A.php'], array_keys($files));
        self::assertStringContainsString('namespace demo\\libs\\T\\A;', $files['src/libs/T/A/A.php']);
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
