<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Workflows;

/**
 * Immutable decision returned by HandlesApprovalGates::awaitApproval().
 */
final class ApprovalDecision
{
    public const STATUS_APPROVED = 'approved';

    public const STATUS_DENIED = 'denied';

    public const STATUS_TIMED_OUT = 'timed_out';

    public function __construct(
        public readonly string $requestId,
        public readonly string $status,
        public readonly ?string $approver = null,
        public readonly ?string $reason = null,
    ) {}

    public static function approved(string $requestId, ?string $approver = null, ?string $reason = null): self
    {
        return new self($requestId, self::STATUS_APPROVED, $approver, $reason);
    }

    public static function denied(string $requestId, ?string $approver = null, ?string $reason = null): self
    {
        return new self($requestId, self::STATUS_DENIED, $approver, $reason);
    }

    public static function timedOut(string $requestId, ?string $reason = null): self
    {
        return new self($requestId, self::STATUS_TIMED_OUT, null, $reason);
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isDenied(): bool
    {
        return $this->status === self::STATUS_DENIED;
    }

    public function isTimedOut(): bool
    {
        return $this->status === self::STATUS_TIMED_OUT;
    }

    /**
     * @return array{request_id: string, status: string, approved: bool, approver: ?string, reason: ?string}
     */
    public function toArray(): array
    {
        return [
            'request_id' => $this->requestId,
            'status' => $this->status,
            'approved' => $this->isApproved(),
            'approver' => $this->approver,
            'reason' => $this->reason,
        ];
    }
}
