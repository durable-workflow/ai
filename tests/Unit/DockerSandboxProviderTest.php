<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Tests\Unit;

use DurableWorkflow\AI\Contracts\V1\DeliveryGuarantee;
use DurableWorkflow\AI\Contracts\V1\SandboxCapability;
use DurableWorkflow\AI\Exceptions\PermanentSandboxProvisionException;
use DurableWorkflow\AI\Exceptions\SandboxGoneException;
use DurableWorkflow\AI\Exceptions\UnsupportedSandboxCapabilityException;
use DurableWorkflow\AI\Providers\DockerSandboxConfig;
use DurableWorkflow\AI\Providers\DockerSandboxProvider;
use DurableWorkflow\AI\SandboxHandle;
use DurableWorkflow\AI\SandboxToolCall;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DockerSandboxProviderTest extends TestCase
{
    private string $leaseRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->leaseRoot = sys_get_temp_dir().'/dwai-docker-test-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->leaseRoot)) {
            foreach (glob($this->leaseRoot.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->leaseRoot);
        }

        parent::tearDown();
    }

    public function test_provision_enforces_resource_limits_and_capabilities_are_explicit(): void
    {
        $commands = [];
        $provider = new DockerSandboxProvider(
            config: new DockerSandboxConfig(
                defaultImage: 'alpine:3.20',
                cpus: '2',
                memory: '1g',
                pidsLimit: 256,
                network: 'none',
                leaseRoot: $this->leaseRoot,
            ),
            runner: static function (array $command) use (&$commands): array {
                $commands[] = $command;

                return ['exit_code' => 0, 'stdout' => "container-ok\n", 'stderr' => ''];
            },
        );

        $capabilities = $provider->capabilities();
        $this->assertSame('docker', $provider->name());
        $this->assertTrue($capabilities->idempotentDestroy);
        $this->assertSame(DeliveryGuarantee::AtLeastOnceEffects, $capabilities->deliveryGuarantee);
        $this->assertTrue($capabilities->supports(SandboxCapability::Snapshot));
        $this->assertTrue($capabilities->supports(SandboxCapability::SnapshotDeletion));
        $this->assertTrue($capabilities->supports(SandboxCapability::Restore));
        $this->assertTrue($capabilities->supports(SandboxCapability::LeaseReconciliation));
        $this->assertFalse($capabilities->supports(SandboxCapability::Suspend));

        $handle = $provider->provision();
        $this->assertSame('docker', $handle->provider);
        $this->assertStringStartsWith('dwai-', $handle->id);
        $this->assertContains('--init', $commands[0]);
        $this->assertContains('--cpus', $commands[0]);
        $this->assertContains('2', $commands[0]);
        $this->assertContains('--memory', $commands[0]);
        $this->assertContains('1g', $commands[0]);
        $this->assertContains('--pids-limit', $commands[0]);
        $this->assertContains('256', $commands[0]);
        $this->assertContains('--network', $commands[0]);
        $this->assertContains('none', $commands[0]);

        $this->expectException(UnsupportedSandboxCapabilityException::class);
        $provider->suspend($handle);
    }

    public function test_interrupted_launch_is_reconciled_from_a_lease_written_before_docker_runs(): void
    {
        $launched = [];
        $removed = [];
        $provider = new DockerSandboxProvider(
            config: new DockerSandboxConfig(leaseRoot: $this->leaseRoot),
            runner: function (array $command) use (&$launched, &$removed): array {
                if ($command[1] === 'rm') {
                    $removed[] = $command[3];

                    return ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
                }

                $nameFlag = array_search('--name', $command, true);
                $this->assertIsInt($nameFlag);
                $sandboxId = $command[$nameFlag + 1];
                $leasePath = $this->leaseRoot.'/'.$sandboxId.'.json';
                $this->assertFileExists($leasePath);
                $launched[] = $sandboxId;

                if (count($launched) === 1) {
                    throw new RuntimeException('Docker launch acknowledgement was lost');
                }

                return ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
            },
        );

        try {
            $provider->provision(['lease_ttl_seconds' => 120]);
            $this->fail('Expected the Docker launch outcome to remain uncertain.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Docker launch acknowledgement was lost', $exception->getMessage());
        }

        $orphan = $launched[0];
        $orphanLease = $this->leaseRoot.'/'.$orphan.'.json';
        $this->assertFileExists($orphanLease);
        file_put_contents($orphanLease, json_encode(['sandbox_id' => $orphan, 'expires_at' => time() - 1], JSON_THROW_ON_ERROR));

        $before = time();
        $replacement = $provider->provision(['lease_ttl_seconds' => 120]);
        $this->assertSame([$orphan], $removed);
        $this->assertFileDoesNotExist($orphanLease);
        $replacementLease = file_get_contents($this->leaseRoot.'/'.$replacement->id.'.json');
        $this->assertIsString($replacementLease);
        $record = json_decode($replacementLease, true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($record);
        $this->assertSame($replacement->id, $record['sandbox_id']);
        $this->assertGreaterThanOrEqual($before + 120, $record['expires_at']);
        $this->assertLessThanOrEqual(time() + 120, $record['expires_at']);
    }

    public function test_provision_rejects_empty_or_flag_injected_image_as_permanent_error(): void
    {
        $provider = new DockerSandboxProvider(
            config: new DockerSandboxConfig(defaultImage: '', leaseRoot: $this->leaseRoot),
            runner: static fn (): array => ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
        );

        try {
            $provider->provision();
            $this->fail('Expected PermanentSandboxProvisionException for empty image.');
        } catch (PermanentSandboxProvisionException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(PermanentSandboxProvisionException::class);
        $provider->provision(['image' => '--privileged']);
    }

    public function test_shell_file_patch_snapshot_reconciliation_and_idempotent_destroy(): void
    {
        $commands = [];
        $committed = [];
        $fileContent = "hello\nworld\n";

        $provider = new DockerSandboxProvider(
            config: new DockerSandboxConfig(leaseRoot: $this->leaseRoot),
            runner: static function (array $command, ?string $input) use (&$commands, &$committed, &$fileContent): array {
                $commands[] = [$command, $input];

                if (($command[1] ?? '') === 'inspect') {
                    return ['exit_code' => 0, 'stdout' => "true\n", 'stderr' => ''];
                }

                if (($command[1] ?? '') === 'image' && ($command[2] ?? '') === 'inspect') {
                    $tag = $command[count($command) - 1];
                    $stdout = in_array('--format', $command, true) ? "/workspace/restored\n" : '[]';

                    return isset($committed[$tag])
                        ? ['exit_code' => 0, 'stdout' => $stdout, 'stderr' => '']
                        : ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: No such image'];
                }

                if (($command[1] ?? '') === 'commit') {
                    $committed[$command[3]] = true;

                    return ['exit_code' => 0, 'stdout' => 'sha256:abc', 'stderr' => ''];
                }

                if (($command[1] ?? '') === 'image' && ($command[2] ?? '') === 'rm') {
                    unset($committed[$command[4] ?? '']);

                    return ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error response from daemon: No such image'];
                }

                if (($command[1] ?? '') === 'rm') {
                    return ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error response from daemon: No such container'];
                }

                if (in_array('cat', $command, true)) {
                    return ['exit_code' => 0, 'stdout' => $fileContent, 'stderr' => ''];
                }

                if ($input !== null) {
                    $fileContent = $input;

                    return ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
                }

                return ['exit_code' => 0, 'stdout' => 'ok', 'stderr' => ''];
            },
        );

        $handle = new SandboxHandle('dwai-test1234', 'docker', ['workdir' => '/workspace']);
        $provider->renewLease($handle, 120);

        $shell = $provider->execute($handle, new SandboxToolCall('op-1', 'shell', [
            'command' => 'echo hi',
            'env' => ['FOO' => 'bar'],
        ]));
        $this->assertTrue($shell->succeeded());

        $patch = $provider->execute($handle, new SandboxToolCall('op-2', 'apply_patch', [
            'path' => 'app.txt',
            'patch' => "@@ -1,2 +1,2 @@\n hello\n-world\n+docker\n",
        ]));
        $this->assertTrue($patch->succeeded());
        $this->assertSame("hello\ndocker\n", $fileContent);

        $firstSnap = $provider->snapshotForOperation($handle, 'snap-op-1');
        $retrySnap = $provider->snapshotForOperation($handle, 'snap-op-1');
        $this->assertSame($firstSnap, $retrySnap);

        $restored = $provider->restore($firstSnap);
        $this->assertSame($firstSnap, $restored->metadata['image']);
        $this->assertSame('/workspace/restored', $restored->metadata['workdir']);

        $provider->deleteSnapshot($firstSnap);
        $provider->destroy($handle);
        $this->assertNotEmpty($commands);
    }

    public function test_in_container_stderr_does_not_false_positive_sandbox_gone_when_container_is_running(): void
    {
        $provider = new DockerSandboxProvider(
            config: new DockerSandboxConfig(leaseRoot: $this->leaseRoot),
            runner: static function (array $command): array {
                if (($command[1] ?? '') === 'inspect') {
                    return ['exit_code' => 0, 'stdout' => "true\n", 'stderr' => ''];
                }

                return ['exit_code' => 1, 'stdout' => '', 'stderr' => 'nginx service is not running'];
            },
        );

        $result = $provider->execute(
            new SandboxHandle('dwai-healthy', 'docker'),
            new SandboxToolCall('op-svc', 'shell', ['command' => 'service nginx status']),
        );

        $this->assertSame(1, $result->exitCode);
        $this->assertSame('nginx service is not running', $result->stderr);
    }

    public function test_missing_container_maps_to_sandbox_gone_and_expired_leases_are_reconciled(): void
    {
        mkdir($this->leaseRoot, 0o755, true);
        file_put_contents(
            $this->leaseRoot.'/dwai-expired.json',
            json_encode(['sandbox_id' => 'dwai-expired', 'expires_at' => time() - 60], JSON_THROW_ON_ERROR),
        );

        $removed = [];
        $provider = new DockerSandboxProvider(
            config: new DockerSandboxConfig(leaseRoot: $this->leaseRoot),
            runner: static function (array $command) use (&$removed): array {
                if (($command[1] ?? '') === 'rm') {
                    $removed[] = $command[3] ?? '';

                    return ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
                }

                if (($command[1] ?? '') === 'inspect') {
                    return ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: No such object: dwai-gone'];
                }

                if (($command[1] ?? '') === 'exec') {
                    return ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error response from daemon: No such container: dwai-gone'];
                }

                return ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
            },
        );

        $provider->provision();
        $this->assertSame(['dwai-expired'], $removed);
        $this->assertFileDoesNotExist($this->leaseRoot.'/dwai-expired.json');

        $this->expectException(SandboxGoneException::class);
        $provider->execute(new SandboxHandle('dwai-gone', 'docker'), new SandboxToolCall('op-gone', 'shell', ['command' => 'pwd']));
    }
}
