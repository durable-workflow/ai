<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Activities\Agent;

use DurableWorkflow\AI\Agent\McpConnectionPool;
use DurableWorkflow\AI\Contracts\V1\PayloadRedactor;
use DurableWorkflow\AI\Exceptions\SandboxConfigurationException;
use DurableWorkflow\AI\Security\PayloadSizeGuard;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Workflow\Exceptions\NonRetryableException;
use Workflow\V2\Activity;

/**
 * Durable activity proxy for invoking tools on an MCP server through a
 * worker-side connection pool with idle-timeout eviction.
 */
final class CallMcpToolActivity extends Activity
{
    public int $tries = 4;

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function handle(
        string $server,
        string $toolName,
        array $arguments = [],
        ?int $maxOutputBytes = null,
    ): array {
        $redactor = app(PayloadRedactor::class);
        $sizeGuard = app(PayloadSizeGuard::class);
        $pool = app(McpConnectionPool::class);

        try {
            if (trim($toolName) === '') {
                throw new InvalidArgumentException('MCP tool name must not be empty.');
            }

            $sizeGuard->maxOutputBytes($maxOutputBytes);
            $transport = $pool->acquire($server);
        } catch (SandboxConfigurationException|InvalidArgumentException $exception) {
            throw new NonRetryableException($exception->getMessage(), previous: $exception);
        }

        try {
            $rawResult = $transport->callTool($toolName, $arguments);
        } catch (Throwable $exception) {
            $pool->close($server);

            throw new RuntimeException(
                $sizeGuard->clampOutput((string) $redactor->redact($exception->getMessage()), $maxOutputBytes),
                $exception->getCode(),
            );
        }

        $redacted = $redactor->redact($rawResult);

        return is_array($redacted)
            ? self::clampStrings($redacted, $sizeGuard, $maxOutputBytes)
            : ['result' => $sizeGuard->clampOutput((string) $redacted, $maxOutputBytes)];
    }

    /**
     * @param  array<mixed, mixed>  $payload
     * @return array<mixed, mixed>
     */
    private static function clampStrings(array $payload, PayloadSizeGuard $sizeGuard, ?int $maxOutputBytes): array
    {
        $clamped = [];

        foreach ($payload as $key => $value) {
            if (is_string($value)) {
                $clamped[$key] = $sizeGuard->clampOutput($value, $maxOutputBytes);
            } elseif (is_array($value)) {
                $clamped[$key] = self::clampStrings($value, $sizeGuard, $maxOutputBytes);
            } else {
                $clamped[$key] = $value;
            }
        }

        return $clamped;
    }
}
