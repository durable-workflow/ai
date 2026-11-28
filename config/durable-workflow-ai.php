<?php

declare(strict_types=1);

return [
    'default' => env('DURABLE_AI_SANDBOX_DRIVER', 'local'),

    // Every provisioned sandbox receives a renewable, bounded lease. A failed
    // workflow finalizer can therefore leave a resource alive only until this
    // provider-enforced deadline.
    'lease_ttl_seconds' => (int) env('DURABLE_AI_SANDBOX_LEASE_TTL', 900),

    'drivers' => [
        'local' => [
            'workspace_root' => env(
                'DURABLE_AI_LOCAL_WORKSPACE_ROOT',
                storage_path('durable-workflow-ai/workspaces'),
            ),
            'snapshot_root' => env(
                'DURABLE_AI_LOCAL_SNAPSHOT_ROOT',
                storage_path('durable-workflow-ai/snapshots'),
            ),
        ],

        'e2b' => [
            'api_key' => env('E2B_API_KEY', ''),
            'template_id' => env('E2B_TEMPLATE_ID', 'base'),
            'api_base_url' => env('E2B_API_BASE_URL', 'https://api.e2b.app'),
            'sandbox_base_url' => env('E2B_SANDBOX_BASE_URL', 'https://sandbox.e2b.app'),
            'timeout_seconds' => (int) env('E2B_REQUEST_TIMEOUT_SECONDS', 300),
        ],

        'docker' => [
            'binary' => env('DURABLE_AI_DOCKER_BINARY', 'docker'),
            'image' => env('DURABLE_AI_DOCKER_IMAGE', 'alpine:3.20'),
            'workdir' => env('DURABLE_AI_DOCKER_WORKDIR', '/workspace'),
            'cpus' => (string) env('DURABLE_AI_DOCKER_CPUS', '1'),
            'memory' => (string) env('DURABLE_AI_DOCKER_MEMORY', '512m'),
            'pids_limit' => (int) env('DURABLE_AI_DOCKER_PIDS_LIMIT', 128),
            'network' => env('DURABLE_AI_DOCKER_NETWORK', 'none'),
            'lease_root' => env(
                'DURABLE_AI_DOCKER_LEASE_ROOT',
                storage_path('durable-workflow-ai/docker-leases'),
            ),
            'timeout_seconds' => (int) env('DURABLE_AI_DOCKER_TIMEOUT_SECONDS', 60),
        ],
    ],

    // Named secrets resolved at the Activity/Worker boundary so raw credentials
    // never enter workflow history. Map opaque secret names to env/vault values.
    'secrets' => [
        'values' => [
            // 'openai_api_key' => env('OPENAI_API_KEY'),
        ],
    ],

    // Payload redaction applied to sandbox tool outputs and optional worker
    // interceptors before values are persisted in workflow history.
    'redaction' => [
        'enabled' => (bool) env('DURABLE_AI_REDACTION_ENABLED', true),
        'mask' => (string) env('DURABLE_AI_REDACTION_MASK', '[REDACTED]'),
        'sensitive_keys' => [
            'api_key',
            'apikey',
            'authorization',
            'cookie',
            'credential',
            'password',
            'private_key',
            'secret',
            'token',
        ],
        'patterns' => [
            '/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i',
            '/\bsk-(?:proj-|live-|test-)?[A-Za-z0-9_-]{16,}\b/',
            '/\bgh[pousr]_[A-Za-z0-9]{20,}\b/',
        ],
    ],

    // Byte limits enforced by atomic sandbox activities and tool dispatch so
    // oversized command output or file writes do not bloat workflow history.
    'payload_limits' => [
        'max_output_bytes' => (int) env('DURABLE_AI_MAX_OUTPUT_BYTES', 262144),
        'max_file_bytes' => (int) env('DURABLE_AI_MAX_FILE_BYTES', 524288),
        'truncation_marker' => "\n...[TRUNCATED]...",
    ],

    // Pluggable LLM drivers (Prism, Neuron AI, Laravel AI SDK, or custom
    // adapters registered via ModelManager::extend()).
    'models' => [
        'default' => env('DURABLE_AI_MODEL_DRIVER', 'default'),
        'drivers' => [],
    ],

    // Worker-side MCP transport connection pool settings.
    'mcp' => [
        'idle_timeout_seconds' => (int) env('DURABLE_AI_MCP_IDLE_TIMEOUT', 300),
        'max_connections' => (int) env('DURABLE_AI_MCP_MAX_CONNECTIONS', 16),
    ],
];
