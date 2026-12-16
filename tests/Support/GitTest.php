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

    public function testTagsListsLightweightAndAnnotatedTagsOnce(): void
    {
        $origin = $this->fixture(['file.txt' => 'content']);
        $identity = ['-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false', '-c', 'tag.gpgsign=false'];
        $commands = [
            ['init', '-q'],
            ['add', '.'],
            [...$identity, 'commit', '-qm', 'Initial'],
            ['tag', 'v1.0.0'],
            [...$identity, 'tag', '-a', 'v1.1.0', '-m', 'Annotated'],
        ];
        foreach ($commands as $arguments) {
            self::assertSame(0, proc_close(proc_open(['git', '-C', $origin, ...$arguments], [], $pipes)));
        }

        $tags = (new Git())->tags($origin);
        sort($tags);

        self::assertSame(['v1.0.0', 'v1.1.0'], $tags);
    }
}
