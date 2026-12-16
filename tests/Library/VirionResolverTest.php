<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Library;

use ChernegaSergiy\PharAction\Library\VirionResolver;
use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Support\Git;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class VirionResolverTest extends TestCase
{
    public function testTheNewestMatchingTagIsUsed(): void
    {
        $remote = $this->fixture();
        $repoDir = $this->gitRepository(
            $remote,
            'o/r',
            ['virion.yml' => "name: foo\nversion: 1.0.0\nantigen: a\\Foo\n"],
            ['v1.0.0']
        );
        file_put_contents("$repoDir/virion.yml", "name: foo\nversion: 1.2.0\nantigen: a\\Foo\n");
        $git = 'git -C ' . escapeshellarg($repoDir) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false';
        exec("$git commit -qam b && $git tag v1.2.0");

        $resolver = new VirionResolver(new Git("file://$remote"), new Reporter(), $this->fixture());
        ob_start();
        $v1 = $resolver->resolve(['src' => 'o/r/foo', 'version' => '^1.0'], ['5.0.0'], 'x', 'y')->version;
        $v2 = $resolver->resolve(['src' => 'o/r/foo', 'version' => '~1.0.0'], ['5.0.0'], 'x', 'y')->version;
        ob_end_clean();

        self::assertSame('1.2.0', $v1);
        self::assertSame('1.0.0', $v2);
    }
}
