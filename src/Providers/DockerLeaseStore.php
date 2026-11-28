<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Providers;

use DurableWorkflow\AI\Exceptions\SandboxConfigurationException;

/**
 * File-backed lease tracker and reconciler for DockerSandboxProvider.
 */
final class DockerLeaseStore
{
    public function __construct(
        private readonly string $directory,
    ) {
        $this->ensureDirectory();
    }

    public function record(string $sandboxId, int $ttlSeconds): void
    {
        $this->ensureDirectory();
        $payload = json_encode([
            'sandbox_id' => $sandboxId,
            'expires_at' => time() + max(1, $ttlSeconds),
        ], JSON_THROW_ON_ERROR);

        $path = $this->leasePath($sandboxId);
        $pending = $path.'.'.bin2hex(random_bytes(8)).'.tmp';

        try {
            if (@file_put_contents($pending, $payload) !== strlen($payload) || ! @rename($pending, $path)) {
                throw new SandboxConfigurationException("Failed to record Docker lease for [{$sandboxId}].");
            }
        } finally {
            if (is_file($pending)) {
                @unlink($pending);
            }
        }
    }

    public function delete(string $sandboxId): void
    {
        @unlink($this->leasePath($sandboxId));
    }

    /**
     * @param  callable(string): bool  $removeContainer  Returns true when the container is removed or already absent.
     */
    public function reconcileExpired(callable $removeContainer): void
    {
        if (! is_dir($this->directory)) {
            return;
        }

        $now = time();

        foreach (glob($this->directory.DIRECTORY_SEPARATOR.'*.json') ?: [] as $leaseFile) {
            $this->reconcileFile($leaseFile, $now, $removeContainer);
        }
    }

    /**
     * @param  callable(string): bool  $removeContainer
     */
    private function reconcileFile(string $leaseFile, int $now, callable $removeContainer): void
    {
        $raw = @file_get_contents($leaseFile);

        if ($raw === false) {
            return;
        }

        $payload = json_decode($raw, true);
        $sandboxId = is_array($payload) ? ($payload['sandbox_id'] ?? null) : null;
        $expiresAt = is_array($payload) ? ($payload['expires_at'] ?? null) : null;

        if (! is_string($sandboxId) || ! is_int($expiresAt) || $expiresAt > $now) {
            return;
        }

        $validId = preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]+$/', $sandboxId) === 1;

        if (! $validId || $removeContainer($sandboxId)) {
            @unlink($leaseFile);
        }
    }

    private function leasePath(string $sandboxId): string
    {
        return $this->directory.DIRECTORY_SEPARATOR.$sandboxId.'.json';
    }

    private function ensureDirectory(): void
    {
        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0o755, true) && ! is_dir($this->directory)) {
            throw new SandboxConfigurationException("Failed to create Docker lease directory: {$this->directory}");
        }
    }
}
