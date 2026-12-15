<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Shading;

use ChernegaSergiy\PharAction\Shading\Shader;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class ShaderTest extends TestCase
{
    public function testQualifiedReferencesAreShaded(): void
    {
        self::assertSame(
            '<?php namespace P\libs\A\B; use P\libs\A\B\C; new \P\libs\A\B\D(); use A\Bee; "A\B";',
            Shader::shade('<?php namespace A\B; use A\B\C; new \A\B\D(); use A\Bee; "A\B";', 'A\B', 'P\libs\A\B')
        );
    }

    public function testSingleSegmentNamespacesAreShaded(): void
    {
        self::assertSame(
            '<?php namespace P\libs\Lib; function Lib() {}',
            Shader::shade('<?php namespace Lib; function Lib() {}', 'Lib', 'P\libs\Lib')
        );
    }

    public function testDoubleModeAlsoRewritesEscapedStrings(): void
    {
        self::assertSame('"P\\\\A\\\\B"', Shader::shade('"A\\\\B"', 'A\B', 'P\A\B', Shader::DOUBLE));
    }
}
