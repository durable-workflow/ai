<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Providers;

use Closure;
use DurableWorkflow\AI\Contracts\V1\DeliveryGuarantee;
use DurableWorkflow\AI\Contracts\V1\ProviderCapabilities;
use DurableWorkflow\AI\Contracts\V1\SandboxCapability;
use DurableWorkflow\AI\Contracts\V1\SnapshotReconcilingSandboxProvider;
use DurableWorkflow\AI\Exceptions\PermanentSandboxProvisionException;
use DurableWorkflow\AI\Exceptions\SandboxGoneException;
use DurableWorkflow\AI\Exceptions\SandboxPatchException;
use DurableWorkflow\AI\Exceptions\SandboxProvisionException;
use DurableWorkflow\AI\SandboxHandle;
use DurableWorkflow\AI\SandboxToolCall;
use DurableWorkflow\AI\SandboxToolResult;
use DurableWorkflow\AI\Support\UnifiedDiffApplier;
use InvalidArgumentException;
use Symfony\Component\Process\Process;

/**
 * Container-isolated sandbox provider backed by Docker CLI with explicit CPU,
 * memory, PID, network, and --init limits plus bounded lease reconciliation
 * and deterministic image-commit snapshots.
 */
final class DockerSandboxProvider implements SnapshotReconcilingSandboxProvider
{
    private const DEFAULT_LEASE_SECONDS = 900;

    private const MAXIMUM_LEASE_SECONDS = 3600;

    private readonly DockerSandboxConfig $config;

    private readonly DockerLeaseStore $leases;

    /** @var Closure(list<string>, ?string, int): array{exit_code: int, stdout: string, stderr: string} */
    private readonly Closure $runner;

    /**
     * @param  (callable(list<string>, ?string, int): array{exit_code: int, stdout: string, stderr: string})|null  $runner
     */
    public function __construct(
        ?DockerSandboxConfig $config = null,
        ?callable $runner = null,
    ) {
        $this->config = $config ?? new DockerSandboxConfig;
        $this->leases = new DockerLeaseStore($this->config->resolvedLeaseRoot());
        $this->runner = $runner !== null
            ? Closure::fromCallable($runner)
            : static function (array $command, ?string $input, int $timeoutSeconds): array {
                $process = new Process($command, null, null, $input, (float) max(1, $timeoutSeconds));
                $process->run();

                return [
                    'exit_code' => $process->getExitCode() ?? 1,
                    'stdout' => $process->getOutput(),
                    'stderr' => $process->getErrorOutput(),
                ];
            };
    }

    public function name(): string
    {
        return 'docker';
    }

    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            supported: [
                SandboxCapability::Snapshot,
                SandboxCapability::SnapshotDeletion,
                SandboxCapability::Restore,
                SandboxCapability::LeaseReconciliation,
            ],
            deliveryGuarantee: DeliveryGuarantee::AtLeastOnceEffects,
            idempotentDestroy: true,
            maximumLeaseSeconds: self::MAXIMUM_LEASE_SECONDS,
        );
    }

    public function provision(array $options = []): SandboxHandle
    {
        $this->leases->reconcileExpired(function (string $sandboxId): bool {
            $rm = $this->runDocker([$this->config->dockerBinary, 'rm', '-f', $sandboxId]);

            return $rm['exit_code'] === 0 || self::isMissingContainerStderr($rm['stderr']);
        });

        $image = is_string($options['image'] ?? null) && trim($options['image']) !== ''
            ? trim($options['image'])
            : trim($this->config->defaultImage);

        if ($image === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:\/@-]+$/', $image) !== 1) {
            throw new PermanentSandboxProvisionException(
                'Docker sandbox provider requires a valid container image reference.',
            );
        }

        $containerName = 'dwai-'.bin2hex(random_bytes(8));
        $workdir = is_string($options['workdir'] ?? null) && trim($options['workdir']) !== ''
            ? trim($options['workdir'])
            : $this->config->workdir;

        $command = [
            $this->config->dockerBinary,
            'run',
            '-d',
            '--init',
            '--name',
            $containerName,
            '--cpus',
            $this->config->cpus,
            '--memory',
            $this->config->memory,
            '--pids-limit',
            (string) max(16, $this->config->pidsLimit),
            '--network',
            $this->config->network,
            '--workdir',
            $workdir,
            '--label',
            'durable-workflow-ai.managed=true',
            '--label',
            "durable-workflow-ai.sandbox-id={$containerName}",
            $image,
            'sh',
            '-lc',
            'mkdir -p -- "$1" && exec tail -f /dev/null',
            '_',
            $workdir,
        ];

        $leaseTtl = max(1, min(
            (int) ($options['lease_ttl_seconds'] ?? self::DEFAULT_LEASE_SECONDS),
            self::MAXIMUM_LEASE_SECONDS,
        ));
        // An interrupted start can leave a container without an acknowledged handle.
        $this->leases->record($containerName, max(1, $this->config->commandTimeoutSeconds) + $leaseTtl);
        $result = $this->runDocker($command);

        if ($result['exit_code'] !== 0) {
            throw new SandboxProvisionException(
                "Docker provision failed for image [{$image}]: ".trim($result['stderr']),
            );
        }

        $this->leases->record($containerName, $leaseTtl);

        return new SandboxHandle(
            id: $containerName,
            provider: $this->name(),
            metadata: [
                'image' => $image,
                'workdir' => $workdir,
            ],
        );
    }

    public function execute(SandboxHandle $handle, SandboxToolCall $call): SandboxToolResult
    {
        self::assertValidIdentifier($handle->id, '/^[A-Za-z0-9][A-Za-z0-9_.-]+$/', 'sandbox');

        return match ($call->type) {
            'shell' => $this->runShell($handle, $call),
            'read_file' => $this->readFile($handle, $call),
            'write_file' => $this->writeFile($handle, $call),
            'apply_patch' => $this->applyPatch($handle, $call),
            default => new SandboxToolResult(1, stderr: "Unsupported Docker tool type: {$call->type}"),
        };
    }

    public function suspend(SandboxHandle $handle): SandboxHandle
    {
        $this->capabilities()->require(SandboxCapability::Suspend, $this->name());

        return $handle;
    }

    public function resume(SandboxHandle $handle): SandboxHandle
    {
        $this->capabilities()->require(SandboxCapability::Resume, $this->name());

        return $handle;
    }

    public function snapshot(SandboxHandle $handle): string
    {
        $this->capabilities()->require(SandboxCapability::Snapshot, $this->name());
        self::assertValidIdentifier($handle->id, '/^[A-Za-z0-9][A-Za-z0-9_.-]+$/', 'sandbox');

        return $this->commitContainer($handle->id, 'dwai-snap-'.bin2hex(random_bytes(8)).':latest');
    }

    public function snapshotForOperation(SandboxHandle $handle, string $operationId): string
    {
        $this->capabilities()->require(SandboxCapability::Snapshot, $this->name());
        self::assertValidIdentifier($handle->id, '/^[A-Za-z0-9][A-Za-z0-9_.-]+$/', 'sandbox');

        if ($operationId === '') {
            throw new InvalidArgumentException('Snapshot operation id must not be empty.');
        }

        $tag = 'dwai-snap-'.substr(hash('sha256', $operationId), 0, 32).':latest';
        $inspect = $this->runDocker([$this->config->dockerBinary, 'image', 'inspect', $tag]);

        return $inspect['exit_code'] === 0 ? $tag : $this->commitContainer($handle->id, $tag);
    }

    public function restore(string $snapshotId): SandboxHandle
    {
        $this->capabilities()->require(SandboxCapability::Restore, $this->name());
        self::assertValidIdentifier($snapshotId, '/^[A-Za-z0-9][A-Za-z0-9_.:\/@-]+$/', 'snapshot');

        $inspect = $this->runDocker([
            $this->config->dockerBinary,
            'image',
            'inspect',
            '--format',
            '{{.Config.WorkingDir}}',
            $snapshotId,
        ]);

        if ($inspect['exit_code'] !== 0) {
            throw new SandboxProvisionException("Docker snapshot image [{$snapshotId}] was not found.");
        }

        return $this->provision(['image' => $snapshotId, 'workdir' => trim($inspect['stdout'])]);
    }

    public function deleteSnapshot(string $snapshotId): void
    {
        $this->capabilities()->require(SandboxCapability::SnapshotDeletion, $this->name());
        self::assertValidIdentifier($snapshotId, '/^[A-Za-z0-9][A-Za-z0-9_.:\/@-]+$/', 'snapshot');

        $result = $this->runDocker([$this->config->dockerBinary, 'image', 'rm', '-f', $snapshotId]);

        if ($result['exit_code'] !== 0 && ! str_contains(strtolower($result['stderr']), 'no such image')) {
            throw new SandboxProvisionException(
                "Docker snapshot delete failed for [{$snapshotId}]: ".trim($result['stderr']),
            );
        }
    }

    public function renewLease(SandboxHandle $handle, int $ttlSeconds): SandboxHandle
    {
        $this->capabilities()->require(SandboxCapability::LeaseReconciliation, $this->name());
        self::assertValidIdentifier($handle->id, '/^[A-Za-z0-9][A-Za-z0-9_.-]+$/', 'sandbox');

        if (! $this->isContainerRunning($handle->id)) {
            throw new SandboxGoneException("Docker sandbox [{$handle->id}] is not running.");
        }

        $this->leases->record($handle->id, min($ttlSeconds, self::MAXIMUM_LEASE_SECONDS));

        return $handle;
    }

    public function destroy(SandboxHandle $handle): void
    {
        self::assertValidIdentifier($handle->id, '/^[A-Za-z0-9][A-Za-z0-9_.-]+$/', 'sandbox');

        $result = $this->runDocker([$this->config->dockerBinary, 'rm', '-f', $handle->id]);

        if ($result['exit_code'] !== 0 && ! self::isMissingContainerStderr($result['stderr'])) {
            throw new SandboxProvisionException(
                "Docker destroy failed for [{$handle->id}]: ".trim($result['stderr']),
            );
        }

        $this->leases->delete($handle->id);
    }

    private function runShell(SandboxHandle $handle, SandboxToolCall $call): SandboxToolResult
    {
        $command = $call->args['command'] ?? null;

        if (! is_string($command) || $command === '' || str_contains($command, "\0")) {
            return new SandboxToolResult(1, stderr: 'shell tool requires a valid command argument');
        }

        $env = self::extractShellEnvironment($call->args['env'] ?? null);
        $workdir = is_string($call->args['cwd'] ?? null) && $call->args['cwd'] !== ''
            ? $call->args['cwd']
            : (is_string($handle->metadata['workdir'] ?? null) && $handle->metadata['workdir'] !== ''
                ? $handle->metadata['workdir']
                : $this->config->workdir);

        if ($env === false || str_contains($workdir, "\0")) {
            return new SandboxToolResult(1, stderr: 'shell tool env/cwd arguments are invalid');
        }

        $timeout = max(1, (int) ($call->args['timeout'] ?? $this->config->commandTimeoutSeconds));
        $dockerCommand = [$this->config->dockerBinary, 'exec', '-w', $workdir];

        foreach ($env as $key => $value) {
            $dockerCommand[] = '-e';
            $dockerCommand[] = "{$key}={$value}";
        }

        $dockerCommand[] = $handle->id;
        $dockerCommand[] = 'sh';
        $dockerCommand[] = '-lc';
        $dockerCommand[] = $command;

        $result = $this->runDocker($dockerCommand, null, $timeout);
        $this->verifyContainerIfFailed($handle->id, $result);

        return new SandboxToolResult($result['exit_code'], $result['stdout'], $result['stderr']);
    }

    private function readFile(SandboxHandle $handle, SandboxToolCall $call): SandboxToolResult
    {
        $path = $call->args['path'] ?? null;

        if (! is_string($path) || $path === '' || str_contains($path, "\0")) {
            return new SandboxToolResult(1, stderr: 'read_file requires a valid path argument');
        }

        $workdir = is_string($handle->metadata['workdir'] ?? null) && $handle->metadata['workdir'] !== ''
            ? $handle->metadata['workdir']
            : $this->config->workdir;

        $result = $this->runDocker([$this->config->dockerBinary, 'exec', '-w', $workdir, $handle->id, 'cat', '--', $path]);
        $this->verifyContainerIfFailed($handle->id, $result);

        return new SandboxToolResult($result['exit_code'], $result['stdout'], $result['stderr']);
    }

    private function writeFile(SandboxHandle $handle, SandboxToolCall $call): SandboxToolResult
    {
        $path = $call->args['path'] ?? null;

        if (! is_string($path) || $path === '' || str_contains($path, "\0")) {
            return new SandboxToolResult(1, stderr: 'write_file requires a valid path argument');
        }

        $contents = (string) ($call->args['contents'] ?? '');
        $workdir = is_string($handle->metadata['workdir'] ?? null) && $handle->metadata['workdir'] !== ''
            ? $handle->metadata['workdir']
            : $this->config->workdir;

        $result = $this->runDocker([
            $this->config->dockerBinary,
            'exec',
            '-i',
            '-w',
            $workdir,
            $handle->id,
            'sh',
            '-lc',
            'mkdir -p -- "$(dirname -- "$1")" && cat > "$1"',
            '_',
            $path,
        ], $contents);
        $this->verifyContainerIfFailed($handle->id, $result);

        return $result['exit_code'] === 0
            ? new SandboxToolResult(0, 'wrote '.$path.' '.strlen($contents).' bytes')
            : new SandboxToolResult($result['exit_code'], $result['stdout'], $result['stderr']);
    }

    private function applyPatch(SandboxHandle $handle, SandboxToolCall $call): SandboxToolResult
    {
        $path = $call->args['path'] ?? null;
        $patch = $call->args['patch'] ?? null;

        if (! is_string($path) || $path === '' || ! is_string($patch) || $patch === '') {
            return new SandboxToolResult(1, stderr: 'apply_patch requires path and patch arguments');
        }

        $readResult = $this->readFile($handle, new SandboxToolCall($call->operationId, 'read_file', ['path' => $path]));

        if (! $readResult->succeeded()) {
            return $readResult;
        }

        try {
            $updated = UnifiedDiffApplier::apply($readResult->stdout, $patch);
            $writeResult = $this->writeFile(
                $handle,
                new SandboxToolCall($call->operationId, 'write_file', ['path' => $path, 'contents' => $updated]),
            );
            $result = $writeResult->succeeded()
                ? new SandboxToolResult(0, 'patched '.$path.' '.strlen($updated).' bytes')
                : $writeResult;
        } catch (SandboxPatchException $exception) {
            $result = new SandboxToolResult(1, stderr: $exception->getMessage());
        }

        return $result;
    }

    private function commitContainer(string $containerId, string $tag): string
    {
        $result = $this->runDocker([$this->config->dockerBinary, 'commit', $containerId, $tag]);
        $this->verifyContainerIfFailed($containerId, $result);

        if ($result['exit_code'] !== 0) {
            throw new SandboxProvisionException(
                "Docker snapshot failed for [{$containerId}]: ".trim($result['stderr']),
            );
        }

        return $tag;
    }

    /**
     * @param  list<string>  $command
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function runDocker(array $command, ?string $input = null, ?int $timeoutSeconds = null): array
    {
        return ($this->runner)($command, $input, $timeoutSeconds ?? $this->config->commandTimeoutSeconds);
    }

    private function isContainerRunning(string $containerId): bool
    {
        $inspect = $this->runDocker([$this->config->dockerBinary, 'inspect', '-f', '{{.State.Running}}', $containerId]);

        return $inspect['exit_code'] === 0 && trim($inspect['stdout']) === 'true';
    }

    /**
     * Confirm container liveness before classifying a non-zero exec/commit as
     * SandboxGoneException so in-container stderr cannot cause false positives.
     *
     * @param  array{exit_code: int, stdout: string, stderr: string}  $result
     */
    private function verifyContainerIfFailed(string $containerId, array $result): void
    {
        if ($result['exit_code'] === 0) {
            return;
        }

        if (($result['exit_code'] === 125 || self::isMissingContainerStderr($result['stderr']))
            && ! $this->isContainerRunning($containerId)) {
            throw new SandboxGoneException("Docker sandbox [{$containerId}] is gone.");
        }
    }

    private static function isMissingContainerStderr(string $stderr): bool
    {
        $lower = strtolower($stderr);

        return str_contains($lower, 'no such container')
            || str_contains($lower, 'is not running')
            || str_contains($lower, 'no such object');
    }

    /**
     * @return array<string, string>|false
     */
    private static function extractShellEnvironment(mixed $environment): array|false
    {
        if ($environment === null) {
            return [];
        }

        $validated = is_array($environment) ? [] : false;

        if (is_array($environment)) {
            foreach ($environment as $key => $value) {
                if (! is_string($key) || $key === '' || str_contains($key, '=') || str_contains($key, "\0") || ! is_string($value) || str_contains($value, "\0")) {
                    return false;
                }

                $validated[$key] = $value;
            }
        }

        return $validated;
    }

    private static function assertValidIdentifier(string $value, string $pattern, string $kind): void
    {
        if (preg_match($pattern, $value) !== 1) {
            throw new InvalidArgumentException("Invalid Docker {$kind} identifier [{$value}].");
        }
    }
}
