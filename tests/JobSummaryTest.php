<?php

declare(strict_types=1);

use PharAction\JobSummary;

test('JobSummary renders clean build with virions and no findings section', function (): void {
    $markdown = JobSummary::render([
        [
            'project' => 'DemoPlugin',
            'type' => 'plugin',
            'version' => '1.2.3',
            'apis' => ['5.0.0'],
            'path' => '/tmp/build/DemoPlugin.phar',
            'size' => 2048,
            'sha256' => 'abcdef1234567890abcdef1234567890',
            'virions' => [
                [
                    'name' => 'await-generator',
                    'version' => '3.6.1',
                    'antigen' => 'SOFe\\AwaitGenerator',
                    'antibody' => 'demo\\libs\\SOFe\\AwaitGenerator',
                    'origin' => 'SOF3/await-generator@abc',
                ],
            ],
            'phpstan' => ['enabled' => true, 'pmmp' => '5.25.0 (cached)', 'issues' => 0],
            'findings' => [],
        ],
    ]);

    same(true, str_contains($markdown, '| Project | Type | Version | API | PHAR | Size | SHA-256 | Linter | PHPStan |'));
    same(true, str_contains($markdown, '| DemoPlugin | plugin | 1.2.3 | 5.0.0 | `DemoPlugin.phar` | 2.0 KiB | `abcdef123456` | 0 | 0 |'));
    same(true, str_contains($markdown, 'PocketMine-MP (PHPStan): `5.25.0 (cached)`'));
    same(true, str_contains($markdown, '### Virions'));
    same(true, str_contains($markdown, '| DemoPlugin | await-generator | 3.6.1 | SOF3/await-generator@abc |'));
    same(false, str_contains($markdown, '### Findings'));
});

test('JobSummary escapes special characters, shows failure callout, and truncates past 100 findings', function (): void {
    $findings = [];
    for ($i = 1; $i <= 105; $i++) {
        $findings[] = [
            'severity' => 'error',
            'category' => 'phpstan',
            'message' => $i === 1 ? 'Parameter $x expects array<string, mixed>, string|null given.' : "Issue #$i",
            'file' => 'src/Main.php',
            'line' => $i,
        ];
    }

    $markdown = JobSummary::render([
        [
            'project' => 'Broken',
            'type' => 'plugin',
            'version' => '1.0.0',
            'apis' => ['5.0.0'],
            'path' => '/tmp/build/Broken.phar',
            'size' => 1024,
            'sha256' => '1234567890abcdef',
            'virions' => [],
            'phpstan' => ['enabled' => true, 'pmmp' => null, 'issues' => 105],
            'findings' => $findings,
        ],
    ], '105 PHPStan issue(s) found');

    same(true, str_contains($markdown, "> [!CAUTION]\n> Build failed: 105 PHPStan issue(s) found"));
    same(true, str_contains($markdown, '### Findings (105)'));
    same(true, str_contains($markdown, 'array&lt;string, mixed&gt;, string\|null given.'));
    same(true, str_contains($markdown, '_… and 5 more issue(s)._'));
    same(false, str_contains($markdown, 'Issue #101'));
});

test('JobSummary::write appends markdown to summary file', function (): void {
    $file = fixture([]) . '/step_summary.md';
    file_put_contents($file, "Existing header\n");

    JobSummary::write($file, [], 'Something broke');

    $contents = (string) file_get_contents($file);
    same(true, str_starts_with($contents, "Existing header\n## PocketMine-MP PHAR Build"));
    same(true, str_contains($contents, 'Build failed: Something broke'));
});

test('build CLI writes Job Summary on both clean and failing builds', function (): void {
    $runBuild = static function (string $workspace, string $summaryFile, array $extraEnv = []): int {
        $env = array_merge(getenv(), [
            'GITHUB_WORKSPACE' => $workspace,
            'GITHUB_STEP_SUMMARY' => $summaryFile,
            'GITHUB_REPOSITORY' => 'o/r',
            'GITHUB_SHA' => '1234567',
            'INPUT_PATH' => '',
            'INPUT_PROJECT' => '',
            'INPUT_OUTPUT_DIR' => 'build',
            'INPUT_PHPSTAN' => 'false',
            'INPUT_STRICT' => 'false',
            'INPUT_PHPSTAN_FAIL' => 'false',
            'INPUT_SUMMARY' => 'true',
        ], $extraEnv);
        $process = proc_open(
            [PHP_BINARY, '-d', 'phar.readonly=0', dirname(__DIR__) . '/bin/build.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $workspace,
            $env
        );
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return proc_close($process);
    };

    $cleanRoot = fixture([
        'plugin.yml' => "name: CleanDemo\nversion: 1.0.0\nmain: clean\\Main\napi: 5.0.0\n",
        'src/clean/Main.php' => "<?php\ndeclare(strict_types=1);\nnamespace clean;\nfinal class Main {}\n",
    ]);
    $summary1 = fixture([]) . '/summary1.md';
    same(0, $runBuild($cleanRoot, $summary1));
    $md1 = (string) file_get_contents($summary1);
    same(true, str_contains($md1, '| CleanDemo | plugin | 1.0.0 | 5.0.0 | `CleanDemo.phar` |'));
    same(true, str_contains($md1, '`' . substr((string) hash_file('sha256', "$cleanRoot/build/CleanDemo.phar"), 0, 12) . '`'));

    $failRoot = fixture([
        'plugin.yml' => "name: StrictFail\nversion: 1.0.0\nmain: strictfail\\Main\napi: 5.0.0\n",
        'src/strictfail/Main.php' => "<?php\nnamespace strictfail;\nfinal class Main {}\n?>\n",
    ]);
    $summary2 = fixture([]) . '/summary2.md';
    same(1, $runBuild($failRoot, $summary2, ['INPUT_STRICT' => 'true']));
    $md2 = (string) file_get_contents($summary2);
    same(true, str_contains($md2, "> [!CAUTION]\n> Build failed: 1 warning(s) with strict mode enabled"));
    same(true, str_contains($md2, '| StrictFail | lint | warning | `src/strictfail/Main.php:4` | Closing PHP tag should be omitted |'));
});
