<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Tests\Unit;

use DurableWorkflow\AI\Contracts\V1\SecretResolver;
use DurableWorkflow\AI\Exceptions\MissingSecretException;
use DurableWorkflow\AI\Security\ConfigSecretResolver;
use DurableWorkflow\AI\Security\PatternPayloadRedactor;
use DurableWorkflow\AI\Security\RedactingWorkerInterceptor;
use DurableWorkflow\AI\Security\SecretInjector;
use DurableWorkflow\AI\Security\SecretReference;
use Illuminate\Config\Repository as ConfigRepository;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use stdClass;
use Workflow\V2\Interceptors\ActivityInterceptorContext;

final class SecretInjectionAndRedactionTest extends TestCase
{
    public function test_secret_reference_round_trips_without_storing_secret_values(): void
    {
        $ref = SecretReference::named('openai_api_key');
        $serialized = $ref->toArray();

        $this->assertSame(['__durable_ai_secret__' => 'openai_api_key'], $serialized);
        $this->assertTrue(SecretReference::isReference($serialized));
        $this->assertSame('openai_api_key', SecretReference::fromMixed($serialized)?->name);
        $this->assertFalse(SecretReference::isReference(['__durable_ai_secret__' => 'openai_api_key', 'extra' => true]));
        $this->assertFalse(SecretReference::isReference('plain-string'));
    }

    public function test_secret_reference_rejects_empty_names(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SecretReference::named('   ');
    }

    public function test_config_secret_resolver_resolves_registered_secrets_and_fails_closed(): void
    {
        $config = new ConfigRepository([
            'durable-workflow-ai' => [
                'secrets' => [
                    'values' => [
                        'github_token' => 'ghp_example_token_1234567890123456',
                        'empty_secret' => '',
                    ],
                ],
            ],
        ]);

        $resolver = new ConfigSecretResolver($config);

        $this->assertSame('ghp_example_token_1234567890123456', $resolver->resolve('github_token'));

        try {
            $resolver->resolve('unconfigured_secret');
            $this->fail('Expected MissingSecretException for unconfigured secret.');
        } catch (MissingSecretException $exception) {
            $this->assertStringContainsString('unconfigured_secret', $exception->getMessage());
        }

        $this->expectException(MissingSecretException::class);
        $resolver->resolve('empty_secret');
    }

    public function test_secret_injector_resolves_env_secrets_and_inline_secret_references(): void
    {
        $resolver = new class implements SecretResolver
        {
            public function resolve(string $name): string
            {
                return match ($name) {
                    'openai_key' => 'sk-proj-supersecretvalue1234567890',
                    'db_pass' => 'my-very-secret-password',
                    default => throw new MissingSecretException("Missing {$name}"),
                };
            }
        };

        $injector = new SecretInjector($resolver);
        $result = $injector->injectToolArgs([
            'command' => 'env',
            'env' => [
                'NORMAL_VAR' => 'hello',
                'OPENAI_API_KEY' => SecretReference::named('openai_key')->toArray(),
            ],
            'env_secrets' => [
                'DB_PASSWORD' => 'db_pass',
            ],
        ]);

        $this->assertArrayNotHasKey('env_secrets', $result['args']);
        $this->assertSame([
            'NORMAL_VAR' => 'hello',
            'OPENAI_API_KEY' => 'sk-proj-supersecretvalue1234567890',
            'DB_PASSWORD' => 'my-very-secret-password',
        ], $result['args']['env']);
        $this->assertSame([
            'sk-proj-supersecretvalue1234567890',
            'my-very-secret-password',
        ], $result['secrets']);
    }

    public function test_pattern_payload_redactor_masks_secrets_keys_patterns_and_hooks(): void
    {
        $redactor = new PatternPayloadRedactor(
            enabled: true,
            mask: '[REDACTED]',
            sensitiveKeys: ['api_key', 'token', 'password', 'secret'],
            patterns: ['/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i'],
        );

        $redactor->addHook(static function (mixed $payload): mixed {
            if (is_array($payload) && isset($payload['custom']) && is_string($payload['custom'])) {
                $payload['custom'] = str_replace('INTERNAL-999', '[CUSTOM-MASK]', $payload['custom']);
            }

            return $payload;
        });

        $redacted = $redactor->redact(
            [
                'api_key' => 'plain-secret-key',
                'nested' => [
                    'auth_token' => 'tok-123',
                    'accessToken' => 'camel-tok-456',
                    'clientSecret' => 'camel-sec-789',
                    'prompt_tokens' => 512,
                    'completionTokens' => 128,
                    'note' => 'Header: Bearer abc.def.ghi and value=runtime-secret-xyz',
                    'count' => 42,
                ],
                'custom' => 'trace INTERNAL-999 ok',
            ],
            ['runtime-secret-xyz', 'REDACT'],
        );

        $this->assertSame([
            'api_key' => '[REDACTED]',
            'nested' => [
                'auth_token' => '[REDACTED]',
                'accessToken' => '[REDACTED]',
                'clientSecret' => '[REDACTED]',
                'prompt_tokens' => 512,
                'completionTokens' => 128,
                'note' => 'Header: [REDACTED] and value=[REDACTED]',
                'count' => 42,
            ],
            'custom' => 'trace [CUSTOM-MASK] ok',
        ], $redacted);
    }

    public function test_redacting_worker_interceptor_redacts_activity_return_value(): void
    {
        $redactor = new PatternPayloadRedactor(
            enabled: true,
            mask: '[REDACTED]',
            sensitiveKeys: ['secret'],
            patterns: ['/\bsk-[A-Za-z0-9_-]{16,}\b/'],
        );

        $interceptor = new RedactingWorkerInterceptor($redactor);
        $context = new ActivityInterceptorContext(
            workerId: 'worker-1',
            connection: null,
            taskQueue: 'default',
            namespace: 'default',
            task: [],
            activityType: 'test.activity',
            activityClass: stdClass::class,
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

        $output = $interceptor->executeActivity(
            $context,
            static fn (): array => [
                'secret' => 'top-secret',
                'stdout' => 'leaked sk-1234567890abcdef1234',
            ],
        );

        $this->assertSame([
            'secret' => '[REDACTED]',
            'stdout' => 'leaked [REDACTED]',
        ], $output);
    }
}
