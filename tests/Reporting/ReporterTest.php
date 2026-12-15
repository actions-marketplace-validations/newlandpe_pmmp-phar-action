<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Reporting;

use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class ReporterTest extends TestCase
{
    public function testInfoOutputsPlainMessageWithoutRecordingFindings(): void
    {
        $reporter = new Reporter();
        $output = $this->capture(static function () use ($reporter): void {
            $reporter->info('hello');
        });

        self::assertSame('hello' . PHP_EOL, $output);
        self::assertSame([], $reporter->warnings());
        self::assertSame([], $reporter->findings());
    }

    public function testWarningOutputsWorkflowCommandAndRecordsFinding(): void
    {
        $reporter = new Reporter();
        $output = $this->capture(static function () use ($reporter): void {
            $reporter->warning('Unused var', 'src/Main.php', 12, 'lint');
        });

        self::assertSame('::warning file=src/Main.php,line=12::Unused var' . PHP_EOL, $output);
        self::assertSame(['Unused var'], $reporter->warnings());
        self::assertSame([[
            'severity' => 'warning',
            'category' => 'lint',
            'message' => 'Unused var',
            'file' => 'src/Main.php',
            'line' => 12,
        ]], $reporter->findings());
    }

    public function testErrorOutputsWorkflowCommandWithoutAddingToWarnings(): void
    {
        $reporter = new Reporter();
        $output = $this->capture(static function () use ($reporter): void {
            $reporter->error('Type mismatch', 'src/Foo.php', 42, 'phpstan');
        });

        self::assertSame('::error file=src/Foo.php,line=42::Type mismatch' . PHP_EOL, $output);
        self::assertSame([], $reporter->warnings());
        self::assertCount(1, $reporter->findings('phpstan'));
        self::assertSame([], $reporter->findings('lint'));
    }

    public function testEscapesWorkflowCommandMessageAndFileProperties(): void
    {
        $reporter = new Reporter();
        $output = $this->capture(static function () use ($reporter): void {
            $reporter->warning("50% done\r\nnext", 'dir:a,b%c/file.php', 5);
        });

        self::assertSame('::warning file=dir%3Aa%2Cb%25c/file.php,line=5::50%25 done%0D%0Anext' . PHP_EOL, $output);
    }

    public function testOmitsMetadataWhenFileAndLineAreNullAndFiltersFindingsByCategory(): void
    {
        $reporter = new Reporter();
        $output = $this->capture(static function () use ($reporter): void {
            $reporter->warning('plain warn');
            $reporter->error('plain err', category: 'phpstan');
        });

        self::assertSame('::warning::plain warn' . PHP_EOL . '::error::plain err' . PHP_EOL, $output);
        self::assertCount(2, $reporter->findings());
        self::assertCount(1, $reporter->findings('lint'));
        self::assertCount(1, $reporter->findings('phpstan'));
        self::assertSame([], $reporter->findings('other'));
    }

    private function capture(callable $fn): string
    {
        ob_start();
        try {
            $fn();
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }
}
