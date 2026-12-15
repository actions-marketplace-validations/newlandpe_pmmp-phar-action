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

namespace ChernegaSergiy\PharAction\Analysis;

use ChernegaSergiy\PharAction\BuildException;
use ChernegaSergiy\PharAction\Reporting\Reporter;

/** Poggit's source lints. Syntax errors fail the build; the rest are warnings. */
final class Linter
{
    /** @param array<string, mixed> $options the `lint` map of .poggit.yml */
    public function __construct(private readonly Reporter $reporter, private readonly array $options = [])
    {
    }

    /** @param string $file name inside the PHAR */
    public function lint(string $file, string $code, string $annotationPath, bool $checkPsr): void
    {
        try {
            $tokens = \PhpToken::tokenize($code, TOKEN_PARSE);
        } catch (\ParseError $e) {
            if ($this->options['syntaxError'] ?? true) {
                throw new BuildException("Syntax error in $annotationPath on line {$e->getLine()}: {$e->getMessage()}");
            }
            return;
        }

        $namespace = '';
        $previous = null;
        $reported = [];
        foreach ($tokens as $index => $token) {
            if ($token->isIgnorable()) {
                continue;
            }
            if ($token->is(T_CLOSE_TAG) && ($this->options['closeTag'] ?? true)) {
                $this->reporter->warning('Closing PHP tag should be omitted', $annotationPath, $token->line);
            } elseif ($token->is([T_ECHO, T_INLINE_HTML]) && ($this->options['directStdout'] ?? true) && !isset($reported[$token->id])) {
                $reported[$token->id] = true;
                $this->reporter->warning('Direct output to stdout; use the plugin logger', $annotationPath, $token->line);
            } elseif ($token->is(T_NAMESPACE)) {
                $namespace = self::nextName($tokens, $index);
            } elseif ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && !($previous?->is([T_NEW, T_DOUBLE_COLON]) ?? false)) {
                $class = ltrim("$namespace\\" . self::nextName($tokens, $index), '\\');
                $expected = 'src/' . str_replace('\\', '/', $class) . '.php';
                if ($checkPsr && ($this->options['nonPsr'] ?? true) && $expected !== $file) {
                    $this->reporter->warning("Class $class is not in $expected", $annotationPath, $token->line);
                }
            }
            $previous = $token;
        }
    }

    /** @param list<\PhpToken> $tokens */
    private static function nextName(array $tokens, int $index): string
    {
        for ($i = $index + 1; isset($tokens[$i]); $i++) {
            if (!$tokens[$i]->isIgnorable()) {
                return $tokens[$i]->is([T_STRING, T_NAME_QUALIFIED]) ? $tokens[$i]->text : '';
            }
        }
        return '';
    }
}
