<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Support;

use DurableWorkflow\AI\Exceptions\SandboxPatchException;

/**
 * Deterministic, pure-PHP unified diff applier for single-file sandbox patches.
 *
 * Applies all hunks in memory against the original file contents and throws a
 * SandboxPatchException if any hunk header or context/removal line does not
 * match, preventing partial writes.
 */
final class UnifiedDiffApplier
{
    public static function apply(string $original, string $patch): string
    {
        $usesCrlf = str_contains($original, "\r\n");
        $normalizedOriginal = str_replace("\r\n", "\n", $original);
        $normalizedPatch = str_replace("\r\n", "\n", $patch);
        $hunks = self::parseHunks($normalizedPatch);

        if ($hunks === []) {
            throw new SandboxPatchException('Unified diff contains no valid @@ hunks.');
        }

        $hasTrailingNewline = str_ends_with($normalizedOriginal, "\n");
        $lines = self::splitLines($normalizedOriginal);
        $output = [];
        $cursor = 0;

        foreach ($hunks as $hunk) {
            $targetStart = $hunk['old_start'] === 0 ? 0 : $hunk['old_start'] - 1;

            if ($targetStart < $cursor || $targetStart > count($lines)) {
                throw new SandboxPatchException("Patch hunk start line {$hunk['old_start']} is out of range.");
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

        if ($result !== '' && ($hasTrailingNewline || $normalizedOriginal === '')) {
            $result .= "\n";
        }

        return $usesCrlf ? str_replace("\n", "\r\n", $result) : $result;
    }

    /**
     * @return list<string>
     */
    private static function splitLines(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $stripped = str_ends_with($text, "\n") ? substr($text, 0, -1) : $text;

        return explode("\n", $stripped);
    }

    /**
     * @return list<array{old_start: int, old_count: int, new_count: int, lines: list<string>}>
     */
    private static function parseHunks(string $patch): array
    {
        $rawLines = self::splitLines($patch);
        $hunks = [];
        $current = null;
        $oldSeen = 0;
        $newSeen = 0;

        foreach ($rawLines as $line) {
            $header = self::parseHunkHeader($line);

            if ($header !== null) {
                if ($current !== null) {
                    self::assertHunkCounts($current, $oldSeen, $newSeen);
                    $hunks[] = $current;
                }

                $current = $header;
                $oldSeen = 0;
                $newSeen = 0;

                continue;
            }

            if ($current === null || str_starts_with($line, '\\ No newline at end of file')) {
                continue;
            }

            [$current, $oldSeen, $newSeen] = self::appendHunkLine($current, $line, $oldSeen, $newSeen);
        }

        if ($current !== null) {
            self::assertHunkCounts($current, $oldSeen, $newSeen);
            $hunks[] = $current;
        }

        return $hunks;
    }

    /**
     * @return array{old_start: int, old_count: int, new_count: int, lines: list<string>}|null
     */
    private static function parseHunkHeader(string $line): ?array
    {
        if (preg_match('/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/', $line, $matches) !== 1) {
            return null;
        }

        return [
            'old_start' => (int) $matches[1],
            'old_count' => $matches[2] !== '' ? (int) $matches[2] : 1,
            'new_count' => isset($matches[4]) ? (int) $matches[4] : 1,
            'lines' => [],
        ];
    }

    /**
     * @param  array{old_start: int, old_count: int, new_count: int, lines: list<string>}  $hunk
     * @return array{0: array{old_start: int, old_count: int, new_count: int, lines: list<string>}, 1: int, 2: int}
     */
    private static function appendHunkLine(array $hunk, string $line, int $oldSeen, int $newSeen): array
    {
        if (str_starts_with($line, '--- ') || str_starts_with($line, '+++ ')) {
            throw new SandboxPatchException('Multi-file patches are not supported; pass a single-file unified diff.');
        }

        $normalized = $line === '' ? ' ' : $line;
        $prefix = $normalized[0];

        if (! in_array($prefix, [' ', '+', '-'], true)) {
            throw new SandboxPatchException("Unexpected patch line prefix [{$prefix}].");
        }

        $hunk['lines'][] = $normalized;

        if ($prefix !== '+') {
            $oldSeen++;
        }

        if ($prefix !== '-') {
            $newSeen++;
        }

        return [$hunk, $oldSeen, $newSeen];
    }

    /**
     * @param  array{old_start: int, old_count: int, new_count: int, lines: list<string>}  $hunk
     */
    private static function assertHunkCounts(array $hunk, int $oldSeen, int $newSeen): void
    {
        if ($oldSeen !== $hunk['old_count'] || $newSeen !== $hunk['new_count']) {
            throw new SandboxPatchException(
                "Patch hunk line count mismatch (expected -{$hunk['old_count']}/+{$hunk['new_count']}, got -{$oldSeen}/+{$newSeen}).",
            );
        }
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
                throw new SandboxPatchException(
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
