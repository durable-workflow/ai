<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Support;

use RuntimeException;

/**
 * Deterministic, pure-PHP unified diff applier for single-file sandbox patches.
 *
 * Applies all hunks in memory against the original file contents and throws a
 * RuntimeException if any hunk header or context/removal line does not match,
 * preventing partial writes.
 */
final class UnifiedDiffApplier
{
    public static function apply(string $original, string $patch): string
    {
        $normalizedPatch = str_replace("\r\n", "\n", $patch);
        $hunks = self::parseHunks($normalizedPatch);

        if ($hunks === []) {
            throw new RuntimeException('Unified diff contains no valid @@ hunks.');
        }

        $hasTrailingNewline = str_ends_with($original, "\n");
        $lines = $original === '' ? [] : explode("\n", rtrim($original, "\n"));
        $output = [];
        $cursor = 0;

        foreach ($hunks as $hunk) {
            $targetStart = max(0, $hunk['old_start'] - 1);

            if ($targetStart < $cursor || $targetStart > count($lines)) {
                throw new RuntimeException("Patch hunk start line {$hunk['old_start']} is out of range.");
            }

            while ($cursor < $targetStart) {
                $output[] = $lines[$cursor];
                $cursor++;
            }

            [$output, $cursor] = self::applyHunkLines($lines, $output, $cursor, $hunk['lines']);
        }

        while ($cursor < count($lines)) {
            $output[] = $lines[$cursor];
            $cursor++;
        }

        $result = implode("\n", $output);

        if ($result !== '' && ($hasTrailingNewline || $original === '')) {
            $result .= "\n";
        }

        return $result;
    }

    /**
     * @return list<array{old_start: int, lines: list<string>}>
     */
    private static function parseHunks(string $patch): array
    {
        $rawLines = explode("\n", rtrim($patch, "\n"));
        $hunks = [];
        $current = null;

        foreach ($rawLines as $line) {
            if (preg_match('/^@@ -(\d+)(?:,\d+)? \+\d+(?:,\d+)? @@/', $line, $matches) === 1) {
                if ($current !== null) {
                    $hunks[] = $current;
                }

                $current = [
                    'old_start' => (int) $matches[1],
                    'lines' => [],
                ];

                continue;
            }

            if ($current === null || str_starts_with($line, '\\ No newline at end of file')) {
                continue;
            }

            if ($line === '' || in_array($line[0], [' ', '+', '-'], true)) {
                $current['lines'][] = $line === '' ? ' ' : $line;
            }
        }

        if ($current !== null) {
            $hunks[] = $current;
        }

        return $hunks;
    }

    /**
     * @param  list<string>  $sourceLines
     * @param  list<string>  $output
     * @param  list<string>  $hunkLines
     * @return array{0: list<string>, 1: int}
     */
    private static function applyHunkLines(array $sourceLines, array $output, int $cursor, array $hunkLines): array
    {
        foreach ($hunkLines as $hunkLine) {
            $prefix = $hunkLine[0];
            $content = substr($hunkLine, 1);

            if ($prefix === '+') {
                $output[] = $content;

                continue;
            }

            if (! array_key_exists($cursor, $sourceLines) || $sourceLines[$cursor] !== $content) {
                throw new RuntimeException(
                    'Patch hunk mismatch at line '.($cursor + 1).'.',
                );
            }

            if ($prefix === ' ') {
                $output[] = $sourceLines[$cursor];
            }

            $cursor++;
        }

        return [$output, $cursor];
    }
}
