<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Providers;

/**
 * Immutable configuration for DockerSandboxProvider.
 */
final class DockerSandboxConfig
{
    public function __construct(
        public readonly string $dockerBinary = 'docker',
        public readonly string $defaultImage = 'alpine:3.20',
        public readonly string $workdir = '/workspace',
        public readonly string $cpus = '1',
        public readonly string $memory = '512m',
        public readonly int $pidsLimit = 128,
        public readonly string $network = 'none',
        public readonly string $leaseRoot = '',
        public readonly int $commandTimeoutSeconds = 60,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config): self
    {
        return new self(
            dockerBinary: (string) ($config['binary'] ?? 'docker'),
            defaultImage: (string) ($config['image'] ?? 'alpine:3.20'),
            workdir: (string) ($config['workdir'] ?? '/workspace'),
            cpus: (string) ($config['cpus'] ?? '1'),
            memory: (string) ($config['memory'] ?? '512m'),
            pidsLimit: (int) ($config['pids_limit'] ?? 128),
            network: (string) ($config['network'] ?? 'none'),
            leaseRoot: (string) ($config['lease_root'] ?? ''),
            commandTimeoutSeconds: (int) ($config['timeout_seconds'] ?? 60),
        );
    }

    public function resolvedLeaseRoot(): string
    {
        return $this->leaseRoot !== ''
            ? $this->leaseRoot
            : sys_get_temp_dir().'/durable-workflow-ai-docker-leases';
    }
}
