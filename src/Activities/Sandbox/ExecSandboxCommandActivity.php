<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Activities\Sandbox;

use DurableWorkflow\AI\Support\SandboxToolExecutor;
use Workflow\V2\Activity;

/**
 * Atomic sandbox activity for executing a shell command with activity-boundary
 * secret injection, output redaction, and payload size guards.
 */
final class ExecSandboxCommandActivity extends Activity
{
    public int $tries = 4;

    /**
     * @param  array<string, mixed>  $handle
     * @param  array<string, mixed>  $env
     * @param  array<string, string>  $envSecrets
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    public function handle(
        array $handle,
        string $command,
        string $operationId,
        array $env = [],
        array $envSecrets = [],
        ?int $timeout = null,
        ?string $cwd = null,
        ?int $maxOutputBytes = null,
    ): array {
        $args = ['command' => $command];

        if ($env !== []) {
            $args['env'] = $env;
        }

        if ($envSecrets !== []) {
            $args['env_secrets'] = $envSecrets;
        }

        if ($timeout !== null) {
            $args['timeout'] = $timeout;
        }

        if ($cwd !== null) {
            $args['cwd'] = $cwd;
        }

        return app(SandboxToolExecutor::class)->execute($handle, [
            'operation_id' => $operationId,
            'type' => 'shell',
            'args' => $args,
        ], $maxOutputBytes);
    }
}
