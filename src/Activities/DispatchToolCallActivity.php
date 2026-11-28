<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Activities;

use DurableWorkflow\AI\Contracts\V1\PayloadRedactor;
use DurableWorkflow\AI\Exceptions\MissingSecretException;
use DurableWorkflow\AI\Exceptions\SandboxGoneException;
use DurableWorkflow\AI\Laravel\SandboxManager;
use DurableWorkflow\AI\SandboxHandle;
use DurableWorkflow\AI\SandboxToolCall;
use DurableWorkflow\AI\SandboxToolResult;
use DurableWorkflow\AI\Security\SecretInjector;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Workflow\Exceptions\NonRetryableException;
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
        $manager = app(SandboxManager::class);
        $sandboxHandle = SandboxHandle::fromArray($handle);
        $provider = $manager->driver($sandboxHandle->provider);
        $sandboxHandle = $provider->renewLease(
            $sandboxHandle,
            $manager->leaseTtlSeconds($provider),
        );

        $toolCall = SandboxToolCall::fromArray($call);

        try {
            $injected = app(SecretInjector::class)->injectToolArgs($toolCall->args);
        } catch (MissingSecretException|InvalidArgumentException $exception) {
            throw new NonRetryableException($exception->getMessage(), previous: $exception);
        }

        $resolvedCall = new SandboxToolCall(
            operationId: $toolCall->operationId,
            type: $toolCall->type,
            args: $injected['args'],
        );

        $redactor = app(PayloadRedactor::class);

        try {
            $result = $provider->execute($sandboxHandle, $resolvedCall);
        } catch (Throwable $exception) {
            throw self::redactException($exception, $redactor, $injected['secrets']);
        }

        $redactedResult = new SandboxToolResult(
            exitCode: $result->exitCode,
            stdout: (string) $redactor->redact($result->stdout, $injected['secrets']),
            stderr: (string) $redactor->redact($result->stderr, $injected['secrets']),
        );

        return $redactedResult->toArray();
    }

    /**
     * @param  list<string>  $secrets
     */
    private static function redactException(
        Throwable $exception,
        PayloadRedactor $redactor,
        array $secrets,
    ): Throwable {
        $redactedMessage = (string) $redactor->redact($exception->getMessage(), $secrets);

        if ($exception instanceof SandboxGoneException) {
            return new SandboxGoneException($redactedMessage, $exception->getCode());
        }

        if ($exception instanceof NonRetryableException) {
            return new NonRetryableException($redactedMessage, $exception->getCode());
        }

        return new RuntimeException($redactedMessage, $exception->getCode());
    }
}
