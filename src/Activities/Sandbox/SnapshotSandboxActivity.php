<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Activities\Sandbox;

use DurableWorkflow\AI\Activities\SnapshotSandboxActivity as BaseSnapshotSandboxActivity;
use Workflow\V2\Activity;

/**
 * Atomic sandbox activity for creating a durable checkpoint snapshot.
 */
final class SnapshotSandboxActivity extends Activity
{
    public int $tries = 4;

    /**
     * @param  array<string, mixed>  $handle
     */
    public function handle(array $handle, ?string $operationId = null): string
    {
        return (new BaseSnapshotSandboxActivity)->handle($handle, $operationId);
    }
}
