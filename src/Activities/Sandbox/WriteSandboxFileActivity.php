<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Activities\Sandbox;

use DurableWorkflow\AI\Exceptions\PayloadLimitExceededException;
use DurableWorkflow\AI\Security\PayloadSizeGuard;
use DurableWorkflow\AI\Support\SandboxToolExecutor;
use Workflow\Exceptions\NonRetryableException;
use Workflow\V2\Activity;

/**
 * Atomic sandbox activity for writing a file with input size guards.
 */
final class WriteSandboxFileActivity extends Activity
{
    public int $tries = 4;

    /**
     * @param  array<string, mixed>  $handle
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    public function handle(
        array $handle,
        string $path,
        string $contents,
        string $operationId,
        ?int $maxInputBytes = null,
    ): array {
        try {
            app(PayloadSizeGuard::class)->assertInputSize($contents, 'contents', $maxInputBytes);
        } catch (PayloadLimitExceededException $exception) {
            throw new NonRetryableException($exception->getMessage(), previous: $exception);
        }

        return app(SandboxToolExecutor::class)->execute($handle, [
            'operation_id' => $operationId,
            'type' => 'write_file',
            'args' => [
                'path' => $path,
                'contents' => $contents,
            ],
        ]);
    }
}
