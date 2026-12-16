<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Shading;

use ChernegaSergiy\PharAction\Shading\PhpSymbols;
use ChernegaSergiy\PharAction\Shading\SymbolShader;
use ChernegaSergiy\PharAction\Shading\SymbolTable;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class SymbolShaderTest extends TestCase
{
    public function testOnlyDeclaredSymbolsAreShadedAndExtensionSymbolsKeepTheirNames(): void
    {
        $table = new SymbolTable();
        PhpSymbols::collect('<?php namespace Grpc; class BaseStub {} class UnaryCall {} function helper() {}', $table);
        $shader = new SymbolShader($table, 'p\vendor\\', ['grpc']);

        self::assertSame(
            '<?php namespace p\vendor\Grpc; new \p\vendor\Grpc\UnaryCall; new \Grpc\Channel; \p\vendor\Grpc\helper(); '
                . 'strlen(\Grpc\OP_SEND); f(true, self::X); $c = \'p\\\\vendor\\\\Grpc\\\\BaseStub\'; $d = \'Grpc\Channel\';',
            $shader->shade(
                '<?php namespace Grpc; new UnaryCall; new Channel; helper(); '
                    . 'strlen(OP_SEND); f(true, self::X); $c = \'Grpc\BaseStub\'; $d = \'Grpc\Channel\';',
                true
            )
        );
    }

    public function testConsumersArePointedAtTheShadedNames(): void
    {
        $table = new SymbolTable();
        PhpSymbols::collect('<?php namespace Grpc; class BaseStub {}', $table);

        self::assertSame(
            '<?php namespace my; use Grpc\BaseStub; class C extends \my\vendor\Grpc\BaseStub { function f(\Grpc\Channel $c) {} }',
            (new SymbolShader($table, 'my\vendor\\'))->shade(
                '<?php namespace my; use Grpc\BaseStub; class C extends BaseStub { function f(\Grpc\Channel $c) {} }',
                false
            )
        );
    }
}
