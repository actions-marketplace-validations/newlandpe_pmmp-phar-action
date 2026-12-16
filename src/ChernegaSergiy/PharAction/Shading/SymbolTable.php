<?php

/*
 *
 *  ____  _                 _        _   _
 * |  _ \| |__   __ _ _ __ / \   ___| |_(_) ___  _ __
 * | |_) | '_ \ / _` | '__/ _ \ / __| __| |/ _ \| '_ \
 * |  __/| | | | (_| | | / ___ \ (__| |_| | (_) | | | |
 * |_|   |_| |_|\__,_|_|/_/   \_\___|\__|_|\___/|_| |_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the CSSM Unlimited License v2.0.
 *
 * This license permits unlimited use, modification, and distribution
 * for any purpose while maintaining authorship attribution.
 *
 * The software is provided "as is" without warranty of any kind.
 *
 * @author Serhii Cherneha
 * @link https://chernega.eu.org/
 *
 *
 */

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
