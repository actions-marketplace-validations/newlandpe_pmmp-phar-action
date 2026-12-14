<?php

declare(strict_types=1);

use PharAction\Shader;

test('qualified references are shaded', function (): void {
    same(
        '<?php namespace P\libs\A\B; use P\libs\A\B\C; new \P\libs\A\B\D(); use A\Bee; "A\B";',
        Shader::shade('<?php namespace A\B; use A\B\C; new \A\B\D(); use A\Bee; "A\B";', 'A\B', 'P\libs\A\B')
    );
});

test('single-segment namespaces are shaded', function (): void {
    same(
        '<?php namespace P\libs\Lib; function Lib() {}',
        Shader::shade('<?php namespace Lib; function Lib() {}', 'Lib', 'P\libs\Lib')
    );
});

test('double mode also rewrites escaped strings', function (): void {
    same('"P\\\\A\\\\B"', Shader::shade('"A\\\\B"', 'A\B', 'P\A\B', Shader::DOUBLE));
});
