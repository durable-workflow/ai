<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Laravel;

use DurableWorkflow\AI\Agent\McpConnectionPool;
use DurableWorkflow\AI\Contracts\V1\PayloadRedactor;
use DurableWorkflow\AI\Contracts\V1\SecretResolver;
use DurableWorkflow\AI\Security\ConfigSecretResolver;
use DurableWorkflow\AI\Security\PatternPayloadRedactor;
use DurableWorkflow\AI\Security\PayloadSizeGuard;
use DurableWorkflow\AI\Security\RedactingWorkerInterceptor;
use DurableWorkflow\AI\Security\SecretInjector;
use DurableWorkflow\AI\Support\SandboxToolExecutor;
use Illuminate\Support\ServiceProvider;

final class SandboxServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            dirname(__DIR__, 2).'/config/durable-workflow-ai.php',
            'durable-workflow-ai',
        );

        $this->app->singleton(
            SandboxConfig::class,
            fn ($app): SandboxConfig => new SandboxConfig($app->make('config')),
        );

        $this->app->singleton(
            SandboxManager::class,
            fn ($app): SandboxManager => new SandboxManager(
                $app,
                $app->make(SandboxConfig::class),
            ),
        );

        $this->app->singleton(
            SecretResolver::class,
            fn ($app): SecretResolver => new ConfigSecretResolver($app->make('config')),
        );

        $this->app->singleton(
            SecretInjector::class,
            fn ($app): SecretInjector => new SecretInjector($app->make(SecretResolver::class)),
        );

        $this->app->singleton(
            PayloadRedactor::class,
            function ($app): PayloadRedactor {
                $config = $app->make('config');
                $sensitiveKeys = $config->get('durable-workflow-ai.redaction.sensitive_keys', []);
                $patterns = $config->get('durable-workflow-ai.redaction.patterns', []);

                return new PatternPayloadRedactor(
                    enabled: (bool) $config->get('durable-workflow-ai.redaction.enabled', true),
                    mask: (string) $config->get('durable-workflow-ai.redaction.mask', '[REDACTED]'),
                    sensitiveKeys: is_array($sensitiveKeys) ? array_values(array_filter($sensitiveKeys, 'is_string')) : [],
                    patterns: is_array($patterns) ? array_values(array_filter($patterns, 'is_string')) : [],
                );
            },
        );

        $this->app->singleton(
            RedactingWorkerInterceptor::class,
            fn ($app): RedactingWorkerInterceptor => new RedactingWorkerInterceptor(
                $app->make(PayloadRedactor::class),
            ),
        );

        $this->app->singleton(
            PayloadSizeGuard::class,
            function ($app): PayloadSizeGuard {
                $config = $app->make('config');

                return new PayloadSizeGuard(
                    defaultMaxOutputBytes: (int) $config->get('durable-workflow-ai.payload_limits.max_output_bytes', 262144),
                    defaultMaxFileBytes: (int) $config->get('durable-workflow-ai.payload_limits.max_file_bytes', 524288),
                    truncationMarker: (string) $config->get('durable-workflow-ai.payload_limits.truncation_marker', "\n...[TRUNCATED]..."),
                );
            },
        );

        $this->app->singleton(
            SandboxToolExecutor::class,
            fn ($app): SandboxToolExecutor => new SandboxToolExecutor(
                $app->make(SandboxManager::class),
                $app->make(SecretInjector::class),
                $app->make(PayloadRedactor::class),
                $app->make(PayloadSizeGuard::class),
            ),
        );

        $this->app->singleton(
            ModelManager::class,
            fn ($app): ModelManager => new ModelManager($app, $app->make('config')),
        );

        $this->app->singleton(
            McpConnectionPool::class,
            function ($app): McpConnectionPool {
                $config = $app->make('config');

                return new McpConnectionPool(
                    idleTimeoutSeconds: max(1, (int) $config->get('durable-workflow-ai.mcp.idle_timeout_seconds', 300)),
                    maxConnections: max(1, (int) $config->get('durable-workflow-ai.mcp.max_connections', 16)),
                );
            },
        );
    }

    public function boot(): void
    {
        $this->publishes([
            dirname(__DIR__, 2).'/config/durable-workflow-ai.php' => config_path('durable-workflow-ai.php'),
        ], 'durable-workflow-ai-config');
    }
}
