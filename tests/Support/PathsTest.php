<?php

declare(strict_types=1);

namespace Newlandpe\PharAction\Tests\Support;

use Newlandpe\PharAction\BuildException;
use Newlandpe\PharAction\Support\Paths;
use Newlandpe\PharAction\Tests\TestCase;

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
