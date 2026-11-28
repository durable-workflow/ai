<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Activities\Agent;

use DurableWorkflow\AI\Agent\ModelTurnRequest;
use DurableWorkflow\AI\Agent\ModelTurnResponse;
use DurableWorkflow\AI\Contracts\V1\PayloadRedactor;
use DurableWorkflow\AI\Exceptions\SandboxConfigurationException;
use DurableWorkflow\AI\Laravel\ModelManager;
use DurableWorkflow\AI\Security\PayloadSizeGuard;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Workflow\Exceptions\NonRetryableException;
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
        } catch (SandboxConfigurationException|InvalidArgumentException $exception) {
            throw new NonRetryableException($exception->getMessage(), previous: $exception);
        }

        try {
            $response = $modelDriver->complete($turnRequest);
        } catch (NonRetryableException $exception) {
            throw new NonRetryableException(
                $sizeGuard->clampOutput((string) $redactor->redact($exception->getMessage()), $maxOutputBytes),
                $exception->getCode(),
            );
        } catch (Throwable $exception) {
            throw new RuntimeException(
                $sizeGuard->clampOutput((string) $redactor->redact($exception->getMessage()), $maxOutputBytes),
                $exception->getCode(),
            );
        }

        $redactedContent = $sizeGuard->clampOutput(
            (string) $redactor->redact($response->content),
            $maxOutputBytes,
        );
        /** @var list<array{id: string, name: string, arguments: array<string, mixed>}> $redactedToolCalls */
        $redactedToolCalls = is_array($redactor->redact($response->toolCalls))
            ? $redactor->redact($response->toolCalls)
            : [];

        return (new ModelTurnResponse(
            content: $redactedContent,
            toolCalls: $redactedToolCalls,
            stopReason: $response->stopReason,
            usage: $response->usage,
            model: $response->model,
        ))->toArray();
    }
}
