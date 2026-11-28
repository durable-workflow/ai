<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Activities\Sandbox;

use DurableWorkflow\AI\Activities\RestoreSandboxActivity as BaseRestoreSandboxActivity;
use Workflow\V2\Activity;

/**
 * Atomic sandbox activity for restoring a sandbox from a checkpoint snapshot.
 */
final class RestoreSandboxActivity extends Activity
{
    public int $tries = 5;

    /**
     * @return array<string, mixed>
     */
    public function handle(string $snapshotId, ?string $providerName = null): array
    {
        return (new BaseRestoreSandboxActivity)->handle($snapshotId, $providerName);
    }
}
