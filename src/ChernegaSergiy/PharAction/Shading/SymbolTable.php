<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Shading;

/** The namespaced symbols declared by the packages being shaded. */
final class SymbolTable
{
    public const CLASSES = 'class';
    public const FUNCTIONS = 'function';
    public const CONSTANTS = 'const';

    /** @var array<string, array<string, true>> */
    private array $symbols = [];

    public function add(string $kind, string $name): void
    {
        // Global symbols stay: polyfills only work under their original names.
        if (str_contains($name, '\\')) {
            $this->symbols[$kind][self::key($kind, $name)] = true;
        }
    }

    public function has(string $kind, string $name): bool
    {
        return isset($this->symbols[$kind][self::key($kind, $name)]);
    }

    private static function key(string $kind, string $name): string
    {
        // PHP resolves constant names case-sensitively, everything else not.
        return $kind === self::CONSTANTS ? $name : strtolower($name);
    }
}
