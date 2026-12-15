<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Shading;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

/** Collects what a PHP file declares into a SymbolTable. */
final class PhpSymbols
{
    public static function collect(string $code, SymbolTable $table): void
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());
        $traverser->addVisitor(new class ($table) extends NodeVisitorAbstract {
            public function __construct(private readonly SymbolTable $table)
            {
            }

            public function enterNode(Node $node)
            {
                if ($node instanceof Node\Stmt\ClassLike && $node->namespacedName !== null) {
                    $this->table->add(SymbolTable::CLASSES, $node->namespacedName->toString());
                } elseif ($node instanceof Node\Stmt\Function_) {
                    $this->table->add(SymbolTable::FUNCTIONS, $node->namespacedName->toString());
                } elseif ($node instanceof Node\Stmt\Const_) {
                    foreach ($node->consts as $const) {
                        $this->table->add(SymbolTable::CONSTANTS, $const->namespacedName->toString());
                    }
                }
                return null;
            }
        });
        $traverser->traverse((new ParserFactory())->createForHostVersion()->parse($code) ?? []);
    }
}
