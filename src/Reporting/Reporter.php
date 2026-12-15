<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Reporting;

/** Prints messages as GitHub Actions workflow commands. */
final class Reporter
{
    /** @var list<string> */
    private array $warnings = [];

    /** @var list<array{severity: 'warning'|'error', category: string, message: string, file: ?string, line: ?int}> */
    private array $findings = [];

    public function info(string $message): void
    {
        echo $message, PHP_EOL;
    }

    public function warning(string $message, ?string $file = null, ?int $line = null, string $category = 'lint'): void
    {
        $this->warnings[] = $message;
        $this->findings[] = [
            'severity' => 'warning',
            'category' => $category,
            'message' => $message,
            'file' => $file,
            'line' => $line,
        ];
        $this->emitCommand('warning', $message, $file, $line);
    }

    public function error(string $message, ?string $file = null, ?int $line = null, string $category = 'error'): void
    {
        $this->findings[] = [
            'severity' => 'error',
            'category' => $category,
            'message' => $message,
            'file' => $file,
            'line' => $line,
        ];
        $this->emitCommand('error', $message, $file, $line);
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** @return list<array{severity: 'warning'|'error', category: string, message: string, file: ?string, line: ?int}> */
    public function findings(?string $category = null): array
    {
        if ($category === null) {
            return $this->findings;
        }
        return array_values(array_filter(
            $this->findings,
            static fn (array $finding): bool => $finding['category'] === $category
        ));
    }

    private function emitCommand(string $level, string $message, ?string $file, ?int $line): void
    {
        $props = [];
        if ($file !== null) {
            $props[] = 'file=' . self::escapeProperty($file);
        }
        if ($line !== null) {
            $props[] = 'line=' . $line;
        }
        $meta = $props === [] ? '' : ' ' . implode(',', $props);
        echo '::', $level, $meta, '::', self::escape($message), PHP_EOL;
    }

    private static function escape(string $value): string
    {
        return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $value);
    }

    private static function escapeProperty(string $value): string
    {
        return str_replace([':', ','], ['%3A', '%2C'], self::escape($value));
    }
}
