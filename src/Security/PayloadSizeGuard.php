<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Security;

use DurableWorkflow\AI\Exceptions\PayloadLimitExceededException;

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
    ) {}

    public function maxOutputBytes(?int $override = null): int
    {
        return max(1, $override ?? $this->defaultMaxOutputBytes);
    }

    public function maxFileBytes(?int $override = null): int
    {
        return max(1, $override ?? $this->defaultMaxFileBytes);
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
            return substr($this->truncationMarker, 0, $limit);
        }

        $prefix = substr($output, 0, $limit - $markerLength);

        return $prefix.$this->truncationMarker;
    }
}
