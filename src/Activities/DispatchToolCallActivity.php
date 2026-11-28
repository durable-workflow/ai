<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Activities;

use DurableWorkflow\AI\Support\SandboxToolExecutor;
use Workflow\V2\Activity;

final class DispatchToolCallActivity extends Activity
{
    public int $tries = 4;

    /**
     * @param  array<string, mixed>  $handle
     * @param  array<string, mixed>  $call
     * @return array<string, mixed>
     */
    public function handle(array $handle, array $call): array
    {
        return app(SandboxToolExecutor::class)->execute($handle, $call);
    }
}
