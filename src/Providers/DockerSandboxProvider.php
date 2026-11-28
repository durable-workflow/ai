<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Providers;

use Closure;
use DurableWorkflow\AI\Contracts\V1\DeliveryGuarantee;
use DurableWorkflow\AI\Contracts\V1\ProviderCapabilities;
use DurableWorkflow\AI\Contracts\V1\SandboxCapability;
use DurableWorkflow\AI\Contracts\V1\SnapshotReconcilingSandboxProvider;
use DurableWorkflow\AI\Exceptions\PermanentSandboxProvisionException;
use DurableWorkflow\AI\Exceptions\SandboxConfigurationException;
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
    private const MAXIMUM_LEASE_SECONDS = 3600;

    /** @var Closure(list<string>, ?string, int): array{exit_code: int, stdout: string, stderr: string} */
    private readonly Closure $runner;

    /**
     * @param  (callable(list<string>, ?string, int): array{exit_code: int, stdout: string, stderr: string})|null  $runner
     */
    public function __construct(
        private readonly string $dockerBinary = 'docker',
        private readonly string $defaultImage = 'alpine:3.20',
        private readonly string $workdir = '/workspace',
        private readonly string $cpus = '1',
        private readonly string $memory = '512m',
        private readonly int $pidsLimit = 128,
        private readonly string $network = 'none',
        private readonly string $leaseRoot = '',
        private readonly int $commandTimeoutSeconds = 60,
        ?callable $runner = null,
    ) {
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

        if ($this->resolvedLeaseRoot() !== '') {
            $this->ensureDir($this->resolvedLeaseRoot());
        }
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
        $this->reconcileExpiredLeases();

        $image = is_string($options['image'] ?? null) && trim($options['image']) !== ''
            ? trim($options['image'])
            : trim($this->defaultImage);

        if ($image === '') {
            throw new PermanentSandboxProvisionException(
                'Docker sandbox provider requires a non-empty container image.',
            );
        }

        $containerName = 'dwai-'.bin2hex(random_bytes(8));
        $workdir = is_string($options['workdir'] ?? null) && trim($options['workdir']) !== ''
            ? trim($options['workdir'])
            : $this->workdir;

        $command = [
            $this->dockerBinary,
            'run',
            '-d',
            '--init',
            '--name',
            $containerName,
            '--cpus',
            $this->cpus,
            '--memory',
            $this->memory,
            '--pids-limit',
            (string) max(16, $this->pidsLimit),
            '--network',
            $this->network,
            '--workdir',
            $workdir,
            '--label',
            'durable-workflow-ai.managed=true',
            '--label',
            "durable-workflow-ai.sandbox-id={$containerName}",
            $image,
            'sh',
            '-lc',
            'mkdir -p "$1" && exec sleep 86400',
            '_',
            $workdir,
        ];

        $result = $this->runDocker($command);

        if ($result['exit_code'] !== 0) {
            throw new SandboxProvisionException(
                "Docker provision failed for image [{$image}]: ".trim($result['stderr']),
            );
        }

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
        $this->assertValidContainerId($handle->id);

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
        $this->assertValidContainerId($handle->id);
        $tag = 'dwai-snap-'.bin2hex(random_bytes(8)).':latest';

        return $this->commitContainer($handle->id, $tag);
    }

    public function snapshotForOperation(SandboxHandle $handle, string $operationId): string
    {
        $this->capabilities()->require(SandboxCapability::Snapshot, $this->name());
        $this->assertValidContainerId($handle->id);

        if ($operationId === '') {
            throw new InvalidArgumentException('Snapshot operation id must not be empty.');
        }

        $tag = 'dwai-snap-'.substr(hash('sha256', $operationId), 0, 32).':latest';
        $inspect = $this->runDocker([$this->dockerBinary, 'image', 'inspect', $tag]);

        if ($inspect['exit_code'] === 0) {
            return $tag;
        }

        return $this->commitContainer($handle->id, $tag);
    }

    public function restore(string $snapshotId): SandboxHandle
    {
        $this->capabilities()->require(SandboxCapability::Restore, $this->name());
        $this->assertValidSnapshotTag($snapshotId);

        $inspect = $this->runDocker([$this->dockerBinary, 'image', 'inspect', $snapshotId]);

        if ($inspect['exit_code'] !== 0) {
            throw new SandboxProvisionException("Docker snapshot image [{$snapshotId}] was not found.");
        }

        return $this->provision(['image' => $snapshotId]);
    }

    public function deleteSnapshot(string $snapshotId): void
    {
        $this->capabilities()->require(SandboxCapability::SnapshotDeletion, $this->name());
        $this->assertValidSnapshotTag($snapshotId);

        $result = $this->runDocker([$this->dockerBinary, 'image', 'rm', '-f', $snapshotId]);

        if ($result['exit_code'] !== 0 && ! self::isMissingDockerResource($result['stderr'])) {
            throw new SandboxProvisionException(
                "Docker snapshot delete failed for [{$snapshotId}]: ".trim($result['stderr']),
            );
        }
    }

    public function renewLease(SandboxHandle $handle, int $ttlSeconds): SandboxHandle
    {
        $this->capabilities()->require(SandboxCapability::LeaseReconciliation, $this->name());
        $this->assertValidContainerId($handle->id);

        $inspect = $this->runDocker([$this->dockerBinary, 'inspect', '-f', '{{.State.Running}}', $handle->id]);

        if ($inspect['exit_code'] !== 0 || trim($inspect['stdout']) !== 'true') {
            throw new SandboxGoneException("Docker sandbox [{$handle->id}] is not running.");
        }

        $ttlSeconds = max(1, min($ttlSeconds, self::MAXIMUM_LEASE_SECONDS));
        $payload = json_encode([
            'sandbox_id' => $handle->id,
            'expires_at' => time() + $ttlSeconds,
        ], JSON_THROW_ON_ERROR);

        if (file_put_contents($this->leasePath($handle->id), $payload, LOCK_EX) === false) {
            throw new SandboxConfigurationException("Failed to record Docker lease for [{$handle->id}].");
        }

        return $handle;
    }

    public function destroy(SandboxHandle $handle): void
    {
        $this->assertValidContainerId($handle->id);

        $result = $this->runDocker([$this->dockerBinary, 'rm', '-f', $handle->id]);

        if ($result['exit_code'] !== 0 && ! self::isMissingDockerResource($result['stderr'])) {
            throw new SandboxProvisionException(
                "Docker destroy failed for [{$handle->id}]: ".trim($result['stderr']),
            );
        }

        @unlink($this->leasePath($handle->id));
    }

    private function runShell(SandboxHandle $handle, SandboxToolCall $call): SandboxToolResult
    {
        $command = $call->args['command'] ?? null;

        if (! is_string($command) || $command === '') {
            return new SandboxToolResult(1, stderr: 'shell tool requires a command argument');
        }

        $env = $this->extractShellEnvironment($call->args['env'] ?? null);

        if ($env === false) {
            return new SandboxToolResult(1, stderr: 'shell tool env argument must be a string map');
        }

        $workdir = is_string($call->args['cwd'] ?? null) && $call->args['cwd'] !== ''
            ? $call->args['cwd']
            : $this->handleWorkdir($handle);
        $timeout = max(1, (int) ($call->args['timeout'] ?? $this->commandTimeoutSeconds));

        $dockerCommand = [$this->dockerBinary, 'exec', '-w', $workdir];

        foreach ($env as $key => $value) {
            $dockerCommand[] = '-e';
            $dockerCommand[] = "{$key}={$value}";
        }

        $dockerCommand[] = $handle->id;
        $dockerCommand[] = 'sh';
        $dockerCommand[] = '-lc';
        $dockerCommand[] = $command;

        $result = $this->runDocker($dockerCommand, null, $timeout);
        $this->throwIfContainerGone($handle->id, $result);

        return new SandboxToolResult($result['exit_code'], $result['stdout'], $result['stderr']);
    }

    private function readFile(SandboxHandle $handle, SandboxToolCall $call): SandboxToolResult
    {
        $path = $call->args['path'] ?? null;

        if (! is_string($path) || $path === '' || str_contains($path, "\0")) {
            return new SandboxToolResult(1, stderr: 'read_file requires a valid path argument');
        }

        $result = $this->runDocker([
            $this->dockerBinary,
            'exec',
            '-w',
            $this->handleWorkdir($handle),
            $handle->id,
            'cat',
            '--',
            $path,
        ]);
        $this->throwIfContainerGone($handle->id, $result);

        return new SandboxToolResult($result['exit_code'], $result['stdout'], $result['stderr']);
    }

    private function writeFile(SandboxHandle $handle, SandboxToolCall $call): SandboxToolResult
    {
        $path = $call->args['path'] ?? null;

        if (! is_string($path) || $path === '' || str_contains($path, "\0")) {
            return new SandboxToolResult(1, stderr: 'write_file requires a valid path argument');
        }

        $contents = (string) ($call->args['contents'] ?? '');
        $result = $this->runDocker([
            $this->dockerBinary,
            'exec',
            '-i',
            '-w',
            $this->handleWorkdir($handle),
            $handle->id,
            'sh',
            '-lc',
            'mkdir -p "$(dirname "$1")" && cat > "$1"',
            '_',
            $path,
        ], $contents);
        $this->throwIfContainerGone($handle->id, $result);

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
        $result = $this->runDocker([$this->dockerBinary, 'commit', $containerId, $tag]);
        $this->throwIfContainerGone($containerId, $result);

        if ($result['exit_code'] !== 0) {
            throw new SandboxProvisionException(
                "Docker snapshot failed for [{$containerId}]: ".trim($result['stderr']),
            );
        }

        return $tag;
    }

    private function reconcileExpiredLeases(): void
    {
        $leaseRoot = $this->resolvedLeaseRoot();

        if ($leaseRoot === '' || ! is_dir($leaseRoot)) {
            return;
        }

        $now = time();

        foreach (glob($leaseRoot.DIRECTORY_SEPARATOR.'*.json') ?: [] as $leaseFile) {
            $payload = json_decode((string) file_get_contents($leaseFile), true);
            $sandboxId = is_array($payload) ? ($payload['sandbox_id'] ?? null) : null;
            $expiresAt = is_array($payload) ? ($payload['expires_at'] ?? null) : null;

            if (! is_string($sandboxId) || ! is_int($expiresAt) || $expiresAt > $now) {
                continue;
            }

            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]+$/', $sandboxId) === 1) {
                $this->runDocker([$this->dockerBinary, 'rm', '-f', $sandboxId]);
            }

            @unlink($leaseFile);
        }
    }

    /**
     * @param  list<string>  $command
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function runDocker(array $command, ?string $input = null, ?int $timeoutSeconds = null): array
    {
        return ($this->runner)($command, $input, $timeoutSeconds ?? $this->commandTimeoutSeconds);
    }

    /**
     * @param  array{exit_code: int, stdout: string, stderr: string}  $result
     */
    private function throwIfContainerGone(string $containerId, array $result): void
    {
        if ($result['exit_code'] !== 0 && self::isMissingDockerResource($result['stderr'])) {
            throw new SandboxGoneException("Docker sandbox [{$containerId}] is gone.");
        }
    }

    private static function isMissingDockerResource(string $stderr): bool
    {
        $lower = strtolower($stderr);

        return str_contains($lower, 'no such container')
            || str_contains($lower, 'is not running')
            || str_contains($lower, 'no such image')
            || str_contains($lower, 'no such object');
    }

    /**
     * @return array<string, string>|false
     */
    private function extractShellEnvironment(mixed $environment): array|false
    {
        if ($environment === null) {
            return [];
        }

        $validated = is_array($environment) ? [] : false;

        if (is_array($environment)) {
            foreach ($environment as $key => $value) {
                if (! is_string($key) || $key === '' || str_contains($key, '=') || str_contains($key, "\0") || ! is_string($value)) {
                    return false;
                }

                $validated[$key] = $value;
            }
        }

        return $validated;
    }

    private function handleWorkdir(SandboxHandle $handle): string
    {
        $workdir = $handle->metadata['workdir'] ?? null;

        return is_string($workdir) && $workdir !== '' ? $workdir : $this->workdir;
    }

    private function assertValidContainerId(string $id): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]+$/', $id) !== 1) {
            throw new InvalidArgumentException("Invalid Docker sandbox identifier [{$id}].");
        }
    }

    private function assertValidSnapshotTag(string $tag): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:\/-]+$/', $tag) !== 1) {
            throw new InvalidArgumentException("Invalid Docker snapshot identifier [{$tag}].");
        }
    }

    private function resolvedLeaseRoot(): string
    {
        return $this->leaseRoot !== ''
            ? $this->leaseRoot
            : sys_get_temp_dir().'/durable-workflow-ai-docker-leases';
    }

    private function leasePath(string $id): string
    {
        return $this->resolvedLeaseRoot().DIRECTORY_SEPARATOR.$id.'.json';
    }

    private function ensureDir(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0o755, true) && ! is_dir($directory)) {
            throw new SandboxConfigurationException("Failed to create Docker lease directory: {$directory}");
        }
    }
}
