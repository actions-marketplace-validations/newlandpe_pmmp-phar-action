<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Analysis;

use ChernegaSergiy\PharAction\Analysis\Linter;
use ChernegaSergiy\PharAction\BuildException;
use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class LinterTest extends TestCase
{
    public function testLintWarningsAreCollected(): void
    {
        $reporter = new Reporter();
        ob_start();
        (new Linter($reporter))->lint('src/a/B.php', '<?php namespace a; class C {} echo 1; ?>', 'x.php', true);
        ob_end_clean();

        self::assertCount(3, $reporter->warnings());
    }

    public function testSyntaxErrorsFailTheBuild(): void
    {
        $this->expectException(BuildException::class);
        (new Linter(new Reporter()))->lint('src/B.php', '<?php class {', 'x.php', true);
    }
}
