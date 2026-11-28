<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Support;

use DurableWorkflow\AI\Contracts\V1\PayloadRedactor;
use DurableWorkflow\AI\Exceptions\MissingSecretException;
use DurableWorkflow\AI\Exceptions\SandboxConfigurationException;
use DurableWorkflow\AI\Exceptions\SandboxGoneException;
use DurableWorkflow\AI\Laravel\SandboxManager;
use DurableWorkflow\AI\SandboxHandle;
use DurableWorkflow\AI\SandboxToolCall;
use DurableWorkflow\AI\SandboxToolResult;
use DurableWorkflow\AI\Security\PayloadSizeGuard;
use DurableWorkflow\AI\Security\SecretInjector;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Workflow\Exceptions\NonRetryableException;

/**
 * Shared activity-boundary executor for sandbox tool calls: renews the lease,
 * resolves secret references, redacts outputs and exceptions, and enforces
 * configured payload byte limits.
 */
final class SandboxToolExecutor
{
    public function __construct(
        private readonly SandboxManager $manager,
        private readonly SecretInjector $secretInjector,
        private readonly PayloadRedactor $redactor,
        private readonly PayloadSizeGuard $sizeGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $handle
     * @param  array<string, mixed>  $call
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    public function execute(array $handle, array $call, ?int $maxOutputBytes = null): array
    {
        try {
            $sandboxHandle = SandboxHandle::fromArray($handle);
            $provider = $this->manager->driver($sandboxHandle->provider);
            $toolCall = SandboxToolCall::fromArray($call);
            $this->sizeGuard->maxOutputBytes($maxOutputBytes);
            $injected = $this->secretInjector->injectToolArgs($toolCall->args);
        } catch (MissingSecretException|SandboxConfigurationException|InvalidArgumentException $exception) {
            throw new NonRetryableException($exception->getMessage(), previous: $exception);
        }

        $sandboxHandle = $provider->renewLease(
            $sandboxHandle,
            $this->manager->leaseTtlSeconds($provider),
        );

        $resolvedCall = new SandboxToolCall(
            operationId: $toolCall->operationId,
            type: $toolCall->type,
            args: $injected['args'],
        );

        try {
            $result = $provider->execute($sandboxHandle, $resolvedCall);
        } catch (Throwable $exception) {
            throw $this->redactException($exception, $injected['secrets'], $maxOutputBytes);
        }

        $stdout = $this->sizeGuard->clampOutput(
            (string) $this->redactor->redact($result->stdout, $injected['secrets']),
            $maxOutputBytes,
        );
        $stderr = $this->sizeGuard->clampOutput(
            (string) $this->redactor->redact($result->stderr, $injected['secrets']),
            $maxOutputBytes,
        );

        return (new SandboxToolResult($result->exitCode, $stdout, $stderr))->toArray();
    }

    /**
     * @param  list<string>  $secrets
     */
    private function redactException(Throwable $exception, array $secrets, ?int $maxOutputBytes = null): Throwable
    {
        $redactedMessage = $this->sizeGuard->clampOutput(
            (string) $this->redactor->redact($exception->getMessage(), $secrets),
            $maxOutputBytes,
        );

        if ($exception instanceof SandboxGoneException) {
            return new SandboxGoneException($redactedMessage, $exception->getCode());
        }

        if ($exception instanceof NonRetryableException) {
            return new NonRetryableException($redactedMessage, $exception->getCode());
        }

        return new RuntimeException($redactedMessage, $exception->getCode());
    }
}
