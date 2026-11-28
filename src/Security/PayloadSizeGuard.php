<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Security;

use DurableWorkflow\AI\Exceptions\PayloadLimitExceededException;
use InvalidArgumentException;

/**
 * Enforces byte limits on sandbox activity inputs and outputs so oversized
 * payloads cannot bloat durable workflow history.
 */
final class PayloadSizeGuard
{
    public function __construct(
        private readonly int $defaultMaxOutputBytes = 262144,
        private readonly int $defaultMaxFileBytes = 524288,
        private readonly string $truncationMarker = "\n...[TRUNCATED]...",
    ) {
        self::assertPositiveLimit($this->defaultMaxOutputBytes, 'max_output_bytes');
        self::assertPositiveLimit($this->defaultMaxFileBytes, 'max_file_bytes');
    }

    public function maxOutputBytes(?int $override = null): int
    {
        $limit = $override ?? $this->defaultMaxOutputBytes;
        self::assertPositiveLimit($limit, 'max_output_bytes');

        return $limit;
    }

    public function maxFileBytes(?int $override = null): int
    {
        $limit = $override ?? $this->defaultMaxFileBytes;
        self::assertPositiveLimit($limit, 'max_file_bytes');

        return $limit;
    }

    public function assertInputSize(string $content, string $field, ?int $maxBytes = null): void
    {
        $limit = $this->maxFileBytes($maxBytes);
        $length = strlen($content);

        if ($length > $limit) {
            throw new PayloadLimitExceededException(
                "Sandbox payload [{$field}] of {$length} bytes exceeds the configured limit of {$limit} bytes.",
            );
        }
    }

    public function clampOutput(string $output, ?int $maxBytes = null): string
    {
        $limit = $this->maxOutputBytes($maxBytes);

        if (strlen($output) <= $limit) {
            return $output;
        }

        $markerLength = strlen($this->truncationMarker);

        if ($limit <= $markerLength) {
            return self::safeByteSlice($this->truncationMarker, $limit);
        }

        $prefix = self::safeByteSlice($output, $limit - $markerLength);

        return $prefix.$this->truncationMarker;
    }

    private static function safeByteSlice(string $value, int $maxBytes): string
    {
        if (function_exists('mb_strcut') && preg_match('//u', $value) === 1) {
            return mb_strcut($value, 0, $maxBytes, 'UTF-8');
        }

        return substr($value, 0, $maxBytes);
    }

    private static function assertPositiveLimit(int $limit, string $name): void
    {
        if ($limit < 1) {
            throw new InvalidArgumentException("Sandbox payload limit [{$name}] must be at least 1 byte.");
        }
    }
}
