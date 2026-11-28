<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Workflows\Concerns;

use DurableWorkflow\AI\Workflows\ApprovalDecision;
use InvalidArgumentException;
use Workflow\QueryMethod;
use Workflow\UpdateMethod;

use function Workflow\V2\await;

/**
 * Update- and Query-based Human-in-the-Loop approval gates for high-risk
 * sandbox or agent actions.
 */
trait HandlesApprovalGates
{
    /** @var array{request_id: string, action: string, context: array<string, mixed>}|null */
    private ?array $pendingApproval = null;

    /** @var array<string, ApprovalDecision> */
    private array $approvalDecisions = [];

    /**
     * @return array{request_id: string, status: string, approved: bool, approver: ?string, reason: ?string}
     */
    #[UpdateMethod]
    public function submitApproval(
        string $requestId,
        bool $approved,
        ?string $approver = null,
        ?string $reason = null,
    ): array {
        $normalized = trim($requestId);

        if ($normalized === '') {
            throw new InvalidArgumentException('Approval requestId must not be empty.');
        }

        if (! isset($this->approvalDecisions[$normalized])) {
            $this->approvalDecisions[$normalized] = $approved
                ? ApprovalDecision::approved($normalized, $approver, $reason)
                : ApprovalDecision::denied($normalized, $approver, $reason);
        }

        if (($this->pendingApproval['request_id'] ?? null) === $normalized) {
            $this->pendingApproval = null;
        }

        return $this->approvalDecisions[$normalized]->toArray();
    }

    /**
     * @return array{request_id: string, action: string, context: array<string, mixed>}|null
     */
    #[QueryMethod]
    public function pendingApproval(): ?array
    {
        return $this->pendingApproval;
    }

    /**
     * Pause workflow execution durably until a human approves or denies the
     * requested action, or until the optional timeout elapses.
     *
     * @param  array<string, mixed>  $context
     */
    protected function awaitApproval(
        string $requestId,
        string $action,
        array $context = [],
        ?int $timeoutSeconds = null,
    ): ApprovalDecision {
        $normalized = trim($requestId);

        if ($normalized === '' || trim($action) === '') {
            throw new InvalidArgumentException('Approval requestId and action must not be empty.');
        }

        if ($timeoutSeconds !== null && $timeoutSeconds < 1) {
            throw new InvalidArgumentException('Approval timeoutSeconds must be at least 1 second.');
        }

        $this->pendingApproval = [
            'request_id' => $normalized,
            'action' => $action,
            'context' => $context,
        ];

        $decided = (bool) await(
            fn (): bool => isset($this->approvalDecisions[$normalized]),
            $timeoutSeconds,
        );

        $this->pendingApproval = null;

        if ($decided && isset($this->approvalDecisions[$normalized])) {
            return $this->approvalDecisions[$normalized];
        }

        $timedOut = ApprovalDecision::timedOut($normalized, 'Approval request timed out.');
        $this->approvalDecisions[$normalized] = $timedOut;

        return $timedOut;
    }
}
