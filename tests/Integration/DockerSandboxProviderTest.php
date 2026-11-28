<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Tests\Integration;

use DurableWorkflow\AI\Providers\DockerSandboxConfig;
use DurableWorkflow\AI\Providers\DockerSandboxProvider;
use DurableWorkflow\AI\SandboxToolCall;
use PHPUnit\Framework\TestCase;

final class DockerSandboxProviderTest extends TestCase
{
    public function test_it_restores_the_sandbox_files_and_working_directory(): void
    {
        if (getenv('DURABLE_AI_DOCKER_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set DURABLE_AI_DOCKER_INTEGRATION=1 to test against Docker.');
        }

        $fixtureId = bin2hex(random_bytes(8));
        $leaseRoot = sys_get_temp_dir().'/durable-ai-docker-integration-'.$fixtureId;
        $provider = new DockerSandboxProvider(new DockerSandboxConfig(leaseRoot: $leaseRoot));
        $original = $restored = null;
        $snapshot = null;

        try {
            $original = $provider->provision(['workdir' => '/workspace/project']);
            $write = $provider->execute($original, new SandboxToolCall('write', 'write_file', [
                'path' => 'progress.txt',
                'contents' => "first checkpoint\n",
            ]));
            $this->assertTrue($write->succeeded(), $write->stderr);

            $snapshot = $provider->snapshotForOperation($original, $fixtureId);
            $this->assertSame($snapshot, $provider->snapshotForOperation($original, $fixtureId));
            $provider->destroy($original);

            $restored = $provider->restore($snapshot);
            $pwd = $provider->execute($restored, new SandboxToolCall('pwd', 'shell', ['command' => 'pwd']));
            $this->assertTrue($pwd->succeeded(), $pwd->stderr);
            $this->assertSame('/workspace/project', trim($pwd->stdout));

            $read = $provider->execute($restored, new SandboxToolCall('read', 'read_file', ['path' => 'progress.txt']));
            $this->assertTrue($read->succeeded(), $read->stderr);
            $this->assertSame("first checkpoint\n", $read->stdout);

            $provider->destroy($restored);
            $provider->deleteSnapshot($snapshot);
        } finally {
            try {
                if ($restored !== null) {
                    $provider->destroy($restored);
                } elseif ($original !== null) {
                    $provider->destroy($original);
                }
            } finally {
                try {
                    if ($snapshot !== null) {
                        $provider->deleteSnapshot($snapshot);
                    }
                } finally {
                    rmdir($leaseRoot);
                }
            }
        }
    }
}
