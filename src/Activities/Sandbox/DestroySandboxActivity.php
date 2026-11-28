<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Activities\Sandbox;

use DurableWorkflow\AI\Activities\DestroySandboxActivity as BaseDestroySandboxActivity;
use Workflow\V2\Activity;

/**
 * Atomic sandbox activity for guaranteed idempotent sandbox teardown.
 */
final class DestroySandboxActivity extends Activity
{
    public int $tries = 3;

    /**
     * @param  array<string, mixed>  $handle
     */
    public function handle(array $handle): bool
    {
        return (new BaseDestroySandboxActivity)->handle($handle);
    }
}
