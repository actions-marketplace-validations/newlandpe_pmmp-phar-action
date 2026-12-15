<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests;

use ChernegaSergiy\PharAction\BuildException;

final class BuildExceptionTest extends TestCase
{
    public function testExtendsRuntimeExceptionAndPreservesDetails(): void
    {
        $previous = new \LogicException('Root cause');
        $exception = new BuildException('Build failed', 42, $previous);

        self::assertInstanceOf(\RuntimeException::class, $exception);
        self::assertSame('Build failed', $exception->getMessage());
        self::assertSame(42, $exception->getCode());
        self::assertSame($previous, $exception->getPrevious());
    }
}
