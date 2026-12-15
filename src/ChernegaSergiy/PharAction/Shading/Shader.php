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

/** Moves namespace references under a new prefix, as Poggit's virion injector did. */
final class Shader
{
    public const SYNTAX = 'syntax';
    public const SINGLE = 'single';
    public const DOUBLE = 'double';

    public static function shade(string $code, string $antigen, string $antibody, string $mode = self::SYNTAX): string
    {
        if ($mode === self::SINGLE) {
            return str_replace($antigen, $antibody, $code);
        }
        if ($mode === self::DOUBLE) {
            $escape = static fn (string $name): string => str_replace('\\', '\\\\', $name);
            return str_replace([$antigen, $escape($antigen)], [$antibody, $escape($antibody)], $code);
        }

        $output = '';
        $previous = null;
        foreach (\PhpToken::tokenize($code) as $token) {
            $text = $token->text;
            if ($token->is(T_NAME_FULLY_QUALIFIED)) {
                if ($text === "\\$antigen" || str_starts_with($text, "\\$antigen\\")) {
                    $text = "\\$antibody" . substr($text, strlen($antigen) + 1);
                }
            } elseif ($token->is(T_NAME_QUALIFIED)) {
                if ($text === $antigen || str_starts_with($text, "$antigen\\")) {
                    $text = $antibody . substr($text, strlen($antigen));
                }
            } elseif ($token->is(T_STRING) && $text === $antigen && ($previous?->is([T_NAMESPACE, T_USE]) ?? false)) {
                // A single-segment antigen is tokenized as a plain identifier.
                $text = $antibody;
            }
            $output .= $text;
            if (!$token->isIgnorable()) {
                $previous = $token;
            }
        }
        return $output;
    }
}
