<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Workflows\Concerns;

use DurableWorkflow\AI\Activities\DeleteSnapshotActivity;
use DurableWorkflow\AI\Activities\DestroySandboxActivity;
use DurableWorkflow\AI\Activities\RestoreSandboxActivity;
use DurableWorkflow\AI\Activities\SnapshotSandboxActivity;
use InvalidArgumentException;
use Throwable;
use Workflow\UpdateMethod;

use function Workflow\V2\activity;
use function Workflow\V2\await;

/**
 * Idle-timeout and auto-snapshot lifecycle helpers for multi-turn sandbox
 * workflows: snapshots and tears down idle sandboxes to save compute, then
 * restores transparently when the next user message arrives.
 */
trait ManagesIdleSandbox
{
    /** @var list<array{content: string, metadata: array<string, mixed>}> */
    private array $queuedUserMessages = [];

    private bool $sessionClosed = false;

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{queued: int}
     */
    #[UpdateMethod]
    public function receiveUserMessage(string $content, array $metadata = []): array
    {
        $this->queuedUserMessages[] = [
            'content' => $content,
            'metadata' => $metadata,
        ];

        return ['queued' => count($this->queuedUserMessages)];
    }

    /**
     * @return array{closed: bool}
     */
    #[UpdateMethod]
    public function closeSession(): array
    {
        $this->sessionClosed = true;

        return ['closed' => true];
    }

    /**
     * Wait for the next user message. If the workflow stays idle for
     * $idleTimeoutSeconds while a sandbox is active, snapshot it, retire any
     * superseded snapshot, destroy the idle sandbox (when $destroyOnIdle is
     * true), and restore from the snapshot once a new message arrives.
     *
     * Returns null when the session has been closed with no remaining messages.
     *
     * @param  array<string, mixed>  $handle
     * @return array{content: string, metadata: array<string, mixed>}|null
     */
    protected function awaitNextMessageOrIdleSnapshot(
        array &$handle,
        ?string &$latestSnapshot,
        string $providerName,
        int $idleTimeoutSeconds,
        string $snapshotOperationId,
        bool $destroyOnIdle = true,
    ): ?array {
        if ($idleTimeoutSeconds < 1) {
            throw new InvalidArgumentException('Idle timeout must be at least 1 second.');
        }

        $wokeBeforeIdle = (bool) await(
            fn (): bool => $this->hasPendingWork(),
            $idleTimeoutSeconds,
        );

        if (! $wokeBeforeIdle) {
            if ($handle !== []) {
                $previousSnapshot = $latestSnapshot;
                $latestSnapshot = activity(SnapshotSandboxActivity::class, $handle, $snapshotOperationId);

                if ($previousSnapshot !== null && $previousSnapshot !== $latestSnapshot) {
                    activity(DeleteSnapshotActivity::class, $previousSnapshot, $providerName);
                }

                if ($destroyOnIdle) {
                    try {
                        activity(DestroySandboxActivity::class, $handle);
                    } catch (Throwable) {
                        // Provider lease remains the hard cleanup bound if destroy retries exhaust.
                    }

                    $handle = [];
                }
            }

            await(fn (): bool => $this->hasPendingWork());
        }

        if ($this->queuedUserMessages === []) {
            return null;
        }

        if ($handle === [] && $latestSnapshot !== null) {
            $handle = activity(RestoreSandboxActivity::class, $latestSnapshot, $providerName);
        }

        return array_shift($this->queuedUserMessages);
    }

    private function hasPendingWork(): bool
    {
        return $this->queuedUserMessages !== [] || $this->sessionClosed;
    }
}
