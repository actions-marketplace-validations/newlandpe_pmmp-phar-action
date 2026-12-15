<?php

/*
 *
 *  ____  _                 _        _   _
 * |  _ \| |__   __ _ _ __ / \   ___| |_(_) ___  _ __
 * | |_) | '_ \ / _` | '__/ _ \ / __| __| |/ _ \| '_ \
 * |  __/| | | | (_| | | / ___ \ (__| |_| | (_) | | | |
 * |_|   |_| |_|\__,_|_|/_/   \_\___|\__|_|\___/|_| |_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the CSSM Unlimited License v2.0.
 *
 * This license permits unlimited use, modification, and distribution
 * for any purpose while maintaining authorship attribution.
 *
 * The software is provided "as is" without warranty of any kind.
 *
 * @author Serhii Cherneha
 * @link https://chernega.eu.org/
 *
 *
 */

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Reporting;

/** Renders build results, virions, and lint/PHPStan findings for GitHub Job Summary. */
final class JobSummary
{
    private const MAX_FINDINGS = 100;

    /** @param list<array<string, mixed>> $builds */
    public static function render(array $builds, ?string $failure = null): string
    {
        $sections = ['## PocketMine-MP PHAR Build'];
        if ($failure !== null && $failure !== '') {
            $sections[] = "> [!CAUTION]\n> Build failed: " . self::escapeCell($failure);
        }

        if ($builds !== []) {
            $rows = [
                '| Project | Type | Version | API | PHAR | Size | SHA-256 | Linter | PHPStan |',
                '|---------|------|---------|-----|------|------|---------|--------|---------|',
            ];
            $pmmpLabels = [];
            $virionRows = [];
            $allFindings = [];

            foreach ($builds as $build) {
                $project = (string) ($build['project'] ?? $build['name'] ?? '');
                $type = (string) ($build['type'] ?? 'plugin');
                $version = (string) ($build['version'] ?? '');
                $apis = array_values(array_map('strval', (array) ($build['apis'] ?? [])));
                $apiText = $apis !== [] ? implode(', ', $apis) : '—';
                $pharName = basename((string) ($build['path'] ?? ''));
                $size = sprintf('%.1f KiB', ((int) ($build['size'] ?? 0)) / 1024);
                $sha = substr((string) ($build['sha256'] ?? ''), 0, 12);

                $findings = (array) ($build['findings'] ?? []);
                $lintCount = 0;
                foreach ($findings as $finding) {
                    $finding = (array) $finding;
                    if (($finding['category'] ?? 'lint') !== 'phpstan') {
                        $lintCount++;
                    }
                    $allFindings[] = ['project' => $project, ...$finding];
                }

                $phpstan = (array) ($build['phpstan'] ?? []);
                $phpstanText = empty($phpstan['enabled']) ? 'skipped' : (string) ((int) ($phpstan['issues'] ?? 0));
                if (!empty($phpstan['pmmp'])) {
                    $pmmpLabels[] = (string) $phpstan['pmmp'];
                }

                $rows[] = '| ' . implode(' | ', [
                    self::escapeCell($project),
                    self::escapeCell($type),
                    self::escapeCell($version),
                    self::escapeCell($apiText),
                    '`' . self::escapeCell($pharName) . '`',
                    $size,
                    '`' . self::escapeCell($sha) . '`',
                    (string) $lintCount,
                    self::escapeCell($phpstanText),
                ]) . ' |';

                foreach ((array) ($build['virions'] ?? []) as $virion) {
                    $virion = (array) $virion;
                    $virionRows[] = '| ' . implode(' | ', [
                        self::escapeCell($project),
                        self::escapeCell((string) ($virion['name'] ?? '')),
                        self::escapeCell((string) ($virion['version'] ?? '')),
                        self::escapeCell((string) ($virion['origin'] ?? '')),
                    ]) . ' |';
                }
            }

            $tableBlock = implode("\n", $rows);
            $pmmpLabels = array_values(array_unique($pmmpLabels));
            if ($pmmpLabels !== []) {
                $tableBlock .= "\n\nPocketMine-MP (PHPStan): " . implode(', ', array_map(
                    static fn (string $label): string => '`' . self::escapeCell($label) . '`',
                    $pmmpLabels
                ));
            }
            $sections[] = $tableBlock;

            if ($virionRows !== []) {
                $sections[] = implode("\n", [
                    '### Virions',
                    '',
                    '| Project | Virion | Version | Origin |',
                    '|---------|--------|---------|--------|',
                    ...$virionRows,
                ]);
            }

            if ($allFindings !== []) {
                $total = count($allFindings);
                $shown = array_slice($allFindings, 0, self::MAX_FINDINGS);
                $findingRows = [
                    "### Findings ($total)",
                    '',
                    '| Project | Source | Severity | Location | Message |',
                    '|---------|--------|----------|----------|---------|',
                ];
                foreach ($shown as $finding) {
                    $file = $finding['file'] ?? null;
                    $line = $finding['line'] ?? null;
                    $location = $file !== null
                        ? '`' . self::escapeCell((string) $file . ($line !== null ? ":$line" : '')) . '`'
                        : '—';
                    $findingRows[] = '| ' . implode(' | ', [
                        self::escapeCell((string) ($finding['project'] ?? '')),
                        self::escapeCell((string) ($finding['category'] ?? 'lint')),
                        self::escapeCell((string) ($finding['severity'] ?? 'warning')),
                        $location,
                        self::escapeCell((string) ($finding['message'] ?? '')),
                    ]) . ' |';
                }
                if ($total > self::MAX_FINDINGS) {
                    $remaining = $total - self::MAX_FINDINGS;
                    $findingRows[] = '';
                    $findingRows[] = "_… and $remaining more issue(s)._";
                }
                $sections[] = implode("\n", $findingRows);
            }
        }

        return implode("\n\n", $sections) . "\n";
    }

    /** @param list<array<string, mixed>> $builds */
    public static function write(string $path, array $builds, ?string $failure = null): void
    {
        file_put_contents($path, self::render($builds, $failure) . "\n", FILE_APPEND);
    }

    private static function escapeCell(string $value): string
    {
        return str_replace(["\r\n", "\r", "\n", '|', '<', '>'], [' ', ' ', ' ', '\|', '&lt;', '&gt;'], $value);
    }
}
