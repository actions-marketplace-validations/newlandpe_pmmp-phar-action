<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Support;

use ChernegaSergiy\PharAction\Support\Git;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class GitTest extends TestCase
{
    public function testGitRunsWithAToken(): void
    {
        $origin = $this->fixture(['file.txt' => 'content']);
        $commands = [
            ['init', '-q'],
            ['add', '.'],
            ['-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false', 'commit', '-qm', 'Initial'],
        ];
        foreach ($commands as $arguments) {
            self::assertSame(0, proc_close(proc_open(['git', '-C', $origin, ...$arguments], [], $pipes)));
        }

        $target = $this->fixture() . '/checkout';
        (new Git(token: 'secret'))->checkout($origin, 'HEAD', $target);

        self::assertSame('content', file_get_contents("$target/file.txt"));
    }
}
