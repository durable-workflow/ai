<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Activities\Agent;

use DurableWorkflow\AI\Agent\ModelTurnRequest;
use DurableWorkflow\AI\Agent\ModelTurnResponse;
use DurableWorkflow\AI\Contracts\V1\PayloadRedactor;
use DurableWorkflow\AI\Exceptions\AgentExecutionException;
use DurableWorkflow\AI\Laravel\ModelManager;
use DurableWorkflow\AI\Security\PayloadSizeGuard;
use InvalidArgumentException;
use Throwable;
use Workflow\Exceptions\NonRetryableException;
use Workflow\Exceptions\NonRetryableExceptionContract;
use Workflow\V2\Activity;

/**
 * Durable activity bridge for a single LLM model turn.
 *
 * Checkpoints the model response in workflow history so replays never re-call
 * or re-bill the upstream provider.
 */
final class CallModelActivity extends Activity
{
    public int $tries = 4;

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    public function handle(array $request, ?string $driver = null, ?int $maxOutputBytes = null): array
    {
        $redactor = app(PayloadRedactor::class);
        $sizeGuard = app(PayloadSizeGuard::class);

        try {
            $turnRequest = ModelTurnRequest::fromArray($request);
            $modelDriver = app(ModelManager::class)->driver($driver);
            $sizeGuard->maxOutputBytes($maxOutputBytes);
        } catch (InvalidArgumentException $exception) {
            throw new NonRetryableException($exception->getMessage(), previous: $exception);
        }

        try {
            $response = $modelDriver->complete($turnRequest);
        } catch (Throwable $exception) {
            $message = $sizeGuard->clampOutput(
                (string) $redactor->redact($exception->getMessage()),
                $maxOutputBytes,
            );
            $code = is_int($exception->getCode()) ? $exception->getCode() : 0;

            if ($exception instanceof NonRetryableExceptionContract) {
                throw new NonRetryableException($message, $code);
            }

            throw new AgentExecutionException($message, $code);
        }

        $redactedContent = $sizeGuard->clampOutput(
            (string) $redactor->redact($response->content),
            $maxOutputBytes,
        );
        $redactedToolCallsRaw = $redactor->redact($response->toolCalls);
        /** @var list<array{id: string, name: string, arguments: array<string, mixed>}> $redactedToolCalls */
        $redactedToolCalls = is_array($redactedToolCallsRaw)
            ? self::clampStrings($redactedToolCallsRaw, $sizeGuard, $maxOutputBytes)
            : [];

        return (new ModelTurnResponse(
            content: $redactedContent,
            toolCalls: $redactedToolCalls,
            stopReason: (string) $redactor->redact($response->stopReason),
            usage: $response->usage,
            model: $response->model !== null ? (string) $redactor->redact($response->model) : null,
        ))->toArray();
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
