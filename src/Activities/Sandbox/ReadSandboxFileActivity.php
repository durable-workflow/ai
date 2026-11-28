<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Activities\Sandbox;

use DurableWorkflow\AI\Support\SandboxToolExecutor;
use Workflow\V2\Activity;

/**
 * Atomic sandbox activity for reading a file with output redaction and payload
 * size guards.
 */
final class ReadSandboxFileActivity extends Activity
{
    public int $tries = 4;

    /**
     * @param  array<string, mixed>  $handle
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    public function handle(
        array $handle,
        string $path,
        string $operationId,
        ?int $maxOutputBytes = null,
    ): array {
        return app(SandboxToolExecutor::class)->execute($handle, [
            'operation_id' => $operationId,
            'type' => 'read_file',
            'args' => ['path' => $path],
        ], $maxOutputBytes);
    }
}
