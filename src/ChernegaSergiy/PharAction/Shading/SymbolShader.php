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

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

/**
 * Points references to shaded symbols at their new names.
 *
 * Unlike a prefix replacement, this leaves alone symbols that share a namespace
 * with a package but come from an extension, such as \Grpc\Channel.
 */
final class SymbolShader
{
    /** @param list<string> $extensions required extensions, without the `ext-` prefix */
    public function __construct(
        private readonly SymbolTable $table,
        private readonly string $prefix,
        private readonly array $extensions = []
    ) {
    }

    /** @param bool $moved whether the namespaces declared in this file are themselves shaded */
    public function shade(string $code, bool $moved): string
    {
        $visitor = new class ($this->table, $this->prefix, $this->extensions, $moved) extends NodeVisitorAbstract {
            /** @var list<array{int, int, string}> start, length, replacement */
            public array $edits = [];

            public function __construct(
                private readonly SymbolTable $table,
                private readonly string $prefix,
                private readonly array $extensions,
                private readonly bool $moved
            ) {
            }

            public function enterNode(Node $node)
            {
                if ($node instanceof Node\Stmt\Namespace_) {
                    if ($this->moved && $node->name !== null) {
                        $this->replace($node->name, $this->prefix . $node->name->toString());
                        $node->name->setAttribute('skip', true);
                    }
                } elseif ($node instanceof Node\Stmt\Use_ || $node instanceof Node\Stmt\GroupUse) {
                    // Every reference is rewritten in full, so imports can stay.
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                } elseif ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
                    $node->name->setAttribute('kind', SymbolTable::FUNCTIONS);
                } elseif ($node instanceof Node\Expr\ConstFetch) {
                    $node->name->setAttribute('kind', SymbolTable::CONSTANTS);
                } elseif ($node instanceof Node\Name) {
                    $this->name($node);
                } elseif ($node instanceof Node\Scalar\String_) {
                    $value = ltrim($node->value, '\\');
                    if ($this->table->has(SymbolTable::CLASSES, $value)) {
                        $leading = substr($node->value, 0, strlen($node->value) - strlen($value));
                        $this->replace($node, var_export($leading . $this->prefix . $value, true));
                    }
                }
                return null;
            }

            private function name(Node\Name $name): void
            {
                $kind = $name->getAttribute('kind', SymbolTable::CLASSES);
                if ($name->getAttribute('skip') || ($kind === SymbolTable::CLASSES && $name->isSpecialClassName())
                    || ($kind === SymbolTable::CONSTANTS && in_array($name->toLowerString(), ['true', 'false', 'null'], true))) {
                    return;
                }
                $resolved = $name->getAttribute('resolvedName') ?? ($name->isFullyQualified() ? $name : null);
                // An unqualified function or constant: PHP tries the current namespace first.
                $local = $name->getAttribute('namespacedName')?->toString();
                $target = $resolved?->toString() ?? $local ?? $name->toString();

                if ($this->table->has($kind, $target)) {
                    $this->replace($name, '\\' . $this->prefix . $target);
                } elseif ($this->moved && !$name->isFullyQualified()) {
                    if ($resolved !== null) {
                        $this->replace($name, "\\$target");
                    } elseif ($kind === SymbolTable::CONSTANTS && $local !== null && !defined($name->toString())
                        && in_array(strtolower(explode('\\', $local)[0]), $this->extensions, true)) {
                        // e.g. OP_SEND_MESSAGE in `namespace Grpc` is defined by ext-grpc.
                        $this->replace($name, "\\$local");
                    }
                }
            }

            private function replace(Node $node, string $text): void
            {
                $this->edits[] = [$node->getStartFilePos(), $node->getEndFilePos() - $node->getStartFilePos() + 1, $text];
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
        $traverser->addVisitor($visitor);
        $traverser->traverse((new ParserFactory())->createForHostVersion()->parse($code) ?? []);

        // Splicing from the end keeps earlier offsets and the original formatting.
        usort($visitor->edits, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($visitor->edits as [$start, $length, $text]) {
            $code = substr_replace($code, $text, $start, $length);
        }
        return $code;
    }
}
