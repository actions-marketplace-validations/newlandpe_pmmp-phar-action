<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Shading;

use ChernegaSergiy\PharAction\Shading\SymbolTable;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class SymbolTableTest extends TestCase
{
    public function testMatchesNamespacedClassesAndFunctionsCaseInsensitively(): void
    {
        $table = new SymbolTable();
        $table->add(SymbolTable::CLASSES, 'Vendor\\Pkg\\Client');
        $table->add(SymbolTable::FUNCTIONS, 'Vendor\\Pkg\\helperFn');

        self::assertTrue($table->has(SymbolTable::CLASSES, 'vendor\\pkg\\client'));
        self::assertTrue($table->has(SymbolTable::CLASSES, 'VENDOR\\PKG\\CLIENT'));
        self::assertTrue($table->has(SymbolTable::FUNCTIONS, 'Vendor\\Pkg\\HELPERFN'));
    }

    public function testMatchesNamespacedConstantsCaseSensitively(): void
    {
        $table = new SymbolTable();
        $table->add(SymbolTable::CONSTANTS, 'Vendor\\Pkg\\MY_CONST');

        self::assertTrue($table->has(SymbolTable::CONSTANTS, 'Vendor\\Pkg\\MY_CONST'));
        self::assertFalse($table->has(SymbolTable::CONSTANTS, 'Vendor\\Pkg\\my_const'));
        self::assertFalse($table->has(SymbolTable::CONSTANTS, 'vendor\\pkg\\MY_CONST'));
    }

    public function testIgnoresGlobalSymbolsWithoutNamespace(): void
    {
        $table = new SymbolTable();
        $table->add(SymbolTable::CLASSES, 'GlobalClass');
        $table->add(SymbolTable::FUNCTIONS, 'str_contains');
        $table->add(SymbolTable::CONSTANTS, 'PHP_VERSION');

        self::assertFalse($table->has(SymbolTable::CLASSES, 'GlobalClass'));
        self::assertFalse($table->has(SymbolTable::FUNCTIONS, 'str_contains'));
        self::assertFalse($table->has(SymbolTable::CONSTANTS, 'PHP_VERSION'));
    }

    public function testKeepsSymbolKindsSeparate(): void
    {
        $table = new SymbolTable();
        $table->add(SymbolTable::CLASSES, 'Vendor\\Pkg\\Same');

        self::assertTrue($table->has(SymbolTable::CLASSES, 'Vendor\\Pkg\\Same'));
        self::assertFalse($table->has(SymbolTable::FUNCTIONS, 'Vendor\\Pkg\\Same'));
        self::assertFalse($table->has(SymbolTable::CONSTANTS, 'Vendor\\Pkg\\Same'));
    }
}
