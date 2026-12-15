<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Library;

use ChernegaSergiy\PharAction\Library\LibraryInjector;
use ChernegaSergiy\PharAction\Library\VirionResolver;
use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Support\Git;
use ChernegaSergiy\PharAction\Tests\TestCase;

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
}
