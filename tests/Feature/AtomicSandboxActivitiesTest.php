<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Tests\Feature;

use DurableWorkflow\AI\Activities\ProvisionSandboxActivity;
use DurableWorkflow\AI\Activities\Sandbox\ApplySandboxPatchActivity;
use DurableWorkflow\AI\Activities\Sandbox\DestroySandboxActivity;
use DurableWorkflow\AI\Activities\Sandbox\ExecSandboxCommandActivity;
use DurableWorkflow\AI\Activities\Sandbox\ReadSandboxFileActivity;
use DurableWorkflow\AI\Activities\Sandbox\RestoreSandboxActivity;
use DurableWorkflow\AI\Activities\Sandbox\SnapshotSandboxActivity;
use DurableWorkflow\AI\Activities\Sandbox\WriteSandboxFileActivity;
use DurableWorkflow\AI\Tests\TestCase;
use Workflow\Exceptions\NonRetryableException;

final class AtomicSandboxActivitiesTest extends TestCase
{
    public function test_atomic_sandbox_activities_cover_write_patch_read_exec_snapshot_restore_and_destroy(): void
    {
        config()->set('durable-workflow-ai.secrets.values.build_token', 'tok-atomic-99999');

        $handle = (new ProvisionSandboxActivity)->handle('local');
        $restoredHandle = null;

        try {
            $write = (new WriteSandboxFileActivity)->handle(
                $handle,
                'app.txt',
                "hello\nworld\n",
                'op-write-1',
            );
            $this->assertSame(0, $write['exit_code']);

            $patch = (new ApplySandboxPatchActivity)->handle(
                $handle,
                'app.txt',
                "@@ -1,2 +1,2 @@\n hello\n-world\n+durable\n",
                'op-patch-1',
            );
            $this->assertSame(0, $patch['exit_code']);

            $read = (new ReadSandboxFileActivity)->handle($handle, 'app.txt', 'op-read-1');
            $this->assertSame(0, $read['exit_code']);
            $this->assertSame("hello\ndurable\n", $read['stdout']);

            $exec = (new ExecSandboxCommandActivity)->handle(
                handle: $handle,
                command: 'printf "content=%s secret=%s" "$(tr "\n" " " < app.txt)" "$BUILD_TOKEN"',
                operationId: 'op-exec-1',
                envSecrets: ['BUILD_TOKEN' => 'build_token'],
            );
            $this->assertSame(0, $exec['exit_code']);
            $this->assertSame('content=hello durable  secret=[REDACTED]', $exec['stdout']);

            $snapshotId = (new SnapshotSandboxActivity)->handle($handle, 'op-snap-1');
            $this->assertNotSame('', $snapshotId);

            $restoredHandle = (new RestoreSandboxActivity)->handle($snapshotId, 'local');
            $restoredRead = (new ReadSandboxFileActivity)->handle($restoredHandle, 'app.txt', 'op-read-2');
            $this->assertSame("hello\ndurable\n", $restoredRead['stdout']);
        } finally {
            $this->assertTrue((new DestroySandboxActivity)->handle($handle));

            if ($restoredHandle !== null) {
                $this->assertTrue((new DestroySandboxActivity)->handle($restoredHandle));
            }
        }
    }

    public function test_atomic_activities_enforce_payload_input_and_output_limits(): void
    {
        $handle = (new ProvisionSandboxActivity)->handle('local');

        try {
            $exec = (new ExecSandboxCommandActivity)->handle(
                handle: $handle,
                command: 'printf "%0100d" 0',
                operationId: 'op-large-out',
                maxOutputBytes: 40,
            );
            $this->assertSame(0, $exec['exit_code']);
            $this->assertSame(40, strlen($exec['stdout']));
            $this->assertStringEndsWith('...[TRUNCATED]...', $exec['stdout']);

            $this->expectException(NonRetryableException::class);
            $this->expectExceptionMessage('exceeds the configured limit');

            (new WriteSandboxFileActivity)->handle(
                handle: $handle,
                path: 'big.txt',
                contents: str_repeat('x', 64),
                operationId: 'op-large-in',
                maxInputBytes: 32,
            );
        } finally {
            (new DestroySandboxActivity)->handle($handle);
        }
    }
}
