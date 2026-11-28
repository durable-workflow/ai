<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Tests\Feature;

use DurableWorkflow\AI\Activities\DispatchToolCallActivity;
use DurableWorkflow\AI\Activities\ProvisionSandboxActivity;
use DurableWorkflow\AI\Contracts\V1\PayloadRedactor;
use DurableWorkflow\AI\Contracts\V1\SecretResolver;
use DurableWorkflow\AI\Exceptions\SandboxGoneException;
use DurableWorkflow\AI\Laravel\SandboxManager;
use DurableWorkflow\AI\SandboxHandle;
use DurableWorkflow\AI\SandboxToolCall;
use DurableWorkflow\AI\Security\RedactingWorkerInterceptor;
use DurableWorkflow\AI\Security\SecretReference;
use DurableWorkflow\AI\Tests\Fakes\StubSandboxProvider;
use DurableWorkflow\AI\Tests\TestCase;
use DurableWorkflow\AI\Workflows\SandboxAgentWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use stdClass;
use Workflow\Exceptions\NonRetryableException;
use Workflow\V2\Interceptors\ActivityInterceptorContext;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\WorkflowStub;

final class SecretInjectionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_provider_registers_secret_and_redaction_bindings(): void
    {
        $this->assertInstanceOf(SecretResolver::class, app(SecretResolver::class));
        $this->assertInstanceOf(PayloadRedactor::class, app(PayloadRedactor::class));
        $this->assertInstanceOf(RedactingWorkerInterceptor::class, app(RedactingWorkerInterceptor::class));
    }

    public function test_workflow_injects_secrets_at_activity_boundary_and_redacts_leaked_output(): void
    {
        WorkflowStub::fake();
        $secretValue = 'super-secret-api-value-987654';
        config()->set('durable-workflow-ai.secrets.values.acme_api_token', $secretValue);

        $workflow = WorkflowStub::make(SandboxAgentWorkflow::class);
        $workflow->start(
            toolCalls: [
                [
                    'type' => 'shell',
                    'args' => [
                        'command' => 'printf "len=%s raw=%s" "${#ACME_TOKEN}" "$ACME_TOKEN"',
                        'env_secrets' => [
                            'ACME_TOKEN' => 'acme_api_token',
                        ],
                    ],
                ],
                [
                    'type' => 'shell',
                    'args' => [
                        'command' => 'printf "ref=%s" "$INLINE_TOKEN"',
                        'env' => [
                            'INLINE_TOKEN' => SecretReference::named('acme_api_token')->toArray(),
                        ],
                    ],
                ],
            ],
            provider: 'local',
        );

        $output = $workflow->refresh()->output();

        $this->assertTrue($workflow->completed());
        $this->assertIsArray($output);
        $this->assertSame(0, $output['tool_results'][0]['exit_code']);
        $this->assertSame(
            'len='.strlen($secretValue).' raw=[REDACTED]',
            $output['tool_results'][0]['stdout'],
        );
        $this->assertStringNotContainsString($secretValue, json_encode($output, JSON_THROW_ON_ERROR));

        $this->assertSame(0, $output['tool_results'][1]['exit_code']);
        $this->assertSame('ref=[REDACTED]', $output['tool_results'][1]['stdout']);

        $historyPayload = json_encode(WorkflowHistoryEvent::query()->get()->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($secretValue, $historyPayload);
    }

    public function test_missing_secret_fails_as_non_retryable_activity_error(): void
    {
        $manager = app(SandboxManager::class);
        $provider = $manager->driver('local');
        $handle = $provider->provision();

        try {
            $activity = new DispatchToolCallActivity;

            $this->expectException(NonRetryableException::class);
            $this->expectExceptionMessage('missing_key');

            $activity->handle($handle->toArray(), [
                'operation_id' => 'op-missing-secret',
                'type' => 'shell',
                'args' => [
                    'command' => 'echo hi',
                    'env_secrets' => [
                        'API_KEY' => 'missing_key',
                    ],
                ],
            ]);
        } finally {
            $provider->destroy($handle);
        }
    }

    public function test_provider_exceptions_are_redacted_while_preserving_sandbox_gone_classification(): void
    {
        $secretValue = 'ephemeral-provider-secret-55555';
        config()->set('durable-workflow-ai.secrets.values.provider_secret', $secretValue);

        $stub = new StubSandboxProvider(
            providerName: 'throwing',
            executeHandler: static function (SandboxHandle $handle, SandboxToolCall $call) use ($secretValue): never {
                if ($call->args['command'] === 'gone') {
                    throw new SandboxGoneException("sandbox gone while using {$secretValue}");
                }

                throw new RuntimeException("upstream error with {$secretValue}");
            },
        );
        app(SandboxManager::class)->extend('throwing', static fn (): StubSandboxProvider => $stub);
        $handle = $stub->provision();

        $activity = new DispatchToolCallActivity;

        try {
            $activity->handle($handle->toArray(), [
                'operation_id' => 'op-gone',
                'type' => 'shell',
                'args' => [
                    'command' => 'gone',
                    'env_secrets' => ['TOKEN' => 'provider_secret'],
                ],
            ]);
            $this->fail('Expected SandboxGoneException.');
        } catch (SandboxGoneException $exception) {
            $this->assertStringNotContainsString($secretValue, $exception->getMessage());
            $this->assertStringContainsString('[REDACTED]', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        try {
            $activity->handle($handle->toArray(), [
                'operation_id' => 'op-err',
                'type' => 'shell',
                'args' => [
                    'command' => 'boom',
                    'env_secrets' => ['TOKEN' => 'provider_secret'],
                ],
            ]);
            $this->fail('Expected RuntimeException.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString($secretValue, $exception->getMessage());
            $this->assertStringContainsString('[REDACTED]', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    public function test_redacting_worker_interceptor_excludes_lifecycle_handle_activities_by_default(): void
    {
        $interceptor = app(RedactingWorkerInterceptor::class);
        $context = new ActivityInterceptorContext(
            workerId: 'worker-1',
            connection: null,
            taskQueue: 'default',
            namespace: 'default',
            task: [],
            activityType: ProvisionSandboxActivity::class,
            activityClass: ProvisionSandboxActivity::class,
            arguments: [],
            attemptNumber: 1,
            taskId: 'task-1',
            activityExecutionId: 'exec-1',
            activityAttemptId: 'attempt-1',
            workflowId: 'wf-1',
            runId: 'run-1',
            local: false,
            activity: new stdClass,
        );

        $handlePayload = ['id' => 'sbx-1', 'provider' => 'e2b', 'metadata' => ['token_ttl' => 900]];

        $this->assertSame(
            $handlePayload,
            $interceptor->executeActivity($context, static fn (): array => $handlePayload),
        );
    }
}
