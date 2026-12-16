<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Support;

use ChernegaSergiy\PharAction\BuildException;
use ChernegaSergiy\PharAction\Support\Paths;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class PathsTest extends TestCase
{
    public function testPathsAreNormalized(): void
    {
        self::assertSame('a/c', Paths::normalize('./a//b/../c/'));
    }

    public function testPathsCannotLeaveRepository(): void
    {
        $this->expectException(BuildException::class);
        Paths::normalize('a/../../etc');
    }
}
