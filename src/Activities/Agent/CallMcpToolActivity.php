<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Activities\Agent;

use DurableWorkflow\AI\Agent\McpConnectionPool;
use DurableWorkflow\AI\Contracts\V1\PayloadRedactor;
use DurableWorkflow\AI\Exceptions\AgentExecutionException;
use DurableWorkflow\AI\Security\PayloadSizeGuard;
use InvalidArgumentException;
use Throwable;
use Workflow\Exceptions\NonRetryableException;
use Workflow\Exceptions\NonRetryableExceptionContract;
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

        try {
            if (trim($toolName) === '') {
                throw new InvalidArgumentException('MCP tool name must not be empty.');
            }

            $sizeGuard->maxOutputBytes($maxOutputBytes);
            $pool = app(McpConnectionPool::class);
            $transport = $pool->acquire($server);
        } catch (InvalidArgumentException $exception) {
            throw new NonRetryableException($exception->getMessage(), previous: $exception);
        } catch (Throwable $exception) {
            throw self::wrapException($exception, $redactor, $sizeGuard, $maxOutputBytes);
        }

        try {
            $rawResult = $transport->callTool($toolName, $arguments);
        } catch (Throwable $exception) {
            $pool->close($server);

            throw self::wrapException($exception, $redactor, $sizeGuard, $maxOutputBytes);
        }

        $redacted = $redactor->redact($rawResult);

        return is_array($redacted)
            ? self::clampStrings($redacted, $sizeGuard, $maxOutputBytes)
            : ['result' => $sizeGuard->clampOutput((string) $redacted, $maxOutputBytes)];
    }

    private static function wrapException(
        Throwable $exception,
        PayloadRedactor $redactor,
        PayloadSizeGuard $sizeGuard,
        ?int $maxOutputBytes,
    ): Throwable {
        $message = $sizeGuard->clampOutput(
            (string) $redactor->redact($exception->getMessage()),
            $maxOutputBytes,
        );
        $code = is_int($exception->getCode()) ? $exception->getCode() : 0;

        if ($exception instanceof NonRetryableExceptionContract) {
            return new NonRetryableException($message, $code);
        }

        return new AgentExecutionException($message, $code);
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
