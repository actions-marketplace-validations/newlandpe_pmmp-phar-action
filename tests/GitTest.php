<?php

declare(strict_types=1);

use PharAction\Git;

test('git runs with a token', function (): void {
    $origin = fixture(['file.txt' => 'content']);
    foreach ([['init', '-q'], ['add', '.'], ['-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '-qm', 'Initial']] as $arguments) {
        same(0, proc_close(proc_open(['git', '-C', $origin, ...$arguments], [], $pipes)));
    }

    $target = fixture([]) . '/checkout';
    (new Git(token: 'secret'))->checkout($origin, 'HEAD', $target);

    same('content', file_get_contents("$target/file.txt"));
});
