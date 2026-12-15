<?php

declare(strict_types=1);

namespace PharAction\Tests;

use PharAction\BuildException;
use PharAction\Paths;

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
