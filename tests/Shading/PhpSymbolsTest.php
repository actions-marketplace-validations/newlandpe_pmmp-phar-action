<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Shading;

use ChernegaSergiy\PharAction\Shading\PhpSymbols;
use ChernegaSergiy\PharAction\Shading\SymbolTable;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class PhpSymbolsTest extends TestCase
{
    public function testCollectsClassesInterfacesTraitsEnumsFunctionsAndConstants(): void
    {
        $code = <<<'PHP'
            <?php
            namespace Vendor\Lib;

            class Widget {
                public function make(): object {
                    return new class {};
                }
            }
            interface Contract {}
            trait Helper {}
            enum Status { case Ok; }
            function run(): void {}
            const VERSION = '1.0', FLAG = true;
            PHP;

        $table = new SymbolTable();
        PhpSymbols::collect($code, $table);

        self::assertTrue($table->has(SymbolTable::CLASSES, 'Vendor\\Lib\\Widget'));
        self::assertTrue($table->has(SymbolTable::CLASSES, 'Vendor\\Lib\\Contract'));
        self::assertTrue($table->has(SymbolTable::CLASSES, 'Vendor\\Lib\\Helper'));
        self::assertTrue($table->has(SymbolTable::CLASSES, 'Vendor\\Lib\\Status'));
        self::assertTrue($table->has(SymbolTable::FUNCTIONS, 'Vendor\\Lib\\run'));
        self::assertTrue($table->has(SymbolTable::CONSTANTS, 'Vendor\\Lib\\VERSION'));
        self::assertTrue($table->has(SymbolTable::CONSTANTS, 'Vendor\\Lib\\FLAG'));
    }

    public function testIgnoresGlobalDeclarations(): void
    {
        $code = <<<'PHP'
            <?php
            class GlobalWidget {}
            function globalRun(): void {}
            const GLOBAL_CONST = 1;
            PHP;

        $table = new SymbolTable();
        PhpSymbols::collect($code, $table);

        self::assertFalse($table->has(SymbolTable::CLASSES, 'GlobalWidget'));
        self::assertFalse($table->has(SymbolTable::FUNCTIONS, 'globalRun'));
        self::assertFalse($table->has(SymbolTable::CONSTANTS, 'GLOBAL_CONST'));
    }
}
