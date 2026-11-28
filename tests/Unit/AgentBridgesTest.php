<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Tests\Unit;

use DurableWorkflow\AI\Activities\Sandbox\ExecSandboxCommandActivity;
use DurableWorkflow\AI\Agent\ActivityTool;
use DurableWorkflow\AI\Agent\ActivityToolRegistry;
use DurableWorkflow\AI\Agent\McpConnectionPool;
use DurableWorkflow\AI\Agent\ModelTurnRequest;
use DurableWorkflow\AI\Agent\ModelTurnResponse;
use DurableWorkflow\AI\Contracts\V1\McpTransport;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class AgentBridgesTest extends TestCase
{
    public function test_model_turn_request_and_response_round_trip(): void
    {
        $request = new ModelTurnRequest(
            messages: [['role' => 'user', 'content' => 'Run tests']],
            tools: [['name' => 'run_shell', 'description' => 'Run command', 'input_schema' => ['type' => 'object']]],
            model: 'claude-sonnet',
            system: 'You are a careful engineer.',
            options: ['temperature' => 0],
            operationId: 'turn-1',
        );

        $restoredRequest = ModelTurnRequest::fromArray($request->toArray());
        $this->assertSame($request->toArray(), $restoredRequest->toArray());

        $response = new ModelTurnResponse(
            content: 'Running tests now.',
            toolCalls: [['id' => 'call_1', 'name' => 'run_shell', 'arguments' => ['command' => 'phpunit']]],
            stopReason: 'tool_use',
            usage: ['prompt_tokens' => 100, 'completion_tokens' => 25],
            model: 'claude-sonnet',
        );

        $restoredResponse = ModelTurnResponse::fromArray($response->toArray());
        $this->assertTrue($restoredResponse->hasToolCalls());
        $this->assertSame($response->toArray(), $restoredResponse->toArray());
    }

    public function test_activity_tool_registry_exports_definitions_and_rejects_invalid_classes(): void
    {
        $tool = new ActivityTool(
            name: 'exec_shell',
            activityClass: ExecSandboxCommandActivity::class,
            description: 'Execute a shell command inside the sandbox',
            inputSchema: [
                'type' => 'object',
                'properties' => ['command' => ['type' => 'string']],
                'required' => ['command'],
            ],
        );

        $registry = new ActivityToolRegistry([$tool]);
        $this->assertTrue($registry->has('exec_shell'));
        $this->assertSame('exec_shell', $registry->definitions()[0]['name']);

        $this->expectException(InvalidArgumentException::class);
        /** @phpstan-ignore argument.type */
        new ActivityTool('bad_tool', stdClass::class);
    }

    public function test_mcp_connection_pool_reuses_live_connections_and_evicts_idle_or_overflow(): void
    {
        $now = 1000.0;
        $created = 0;
        $closed = [];

        $pool = new McpConnectionPool(
            idleTimeoutSeconds: 60,
            maxConnections: 2,
            clock: static function () use (&$now): float {
                return $now;
            },
        );

        $factory = static function (string $name) use (&$created, &$closed): McpTransport {
            $id = ++$created;
            $onClose = static function (string $label) use (&$closed): void {
                $closed[] = $label;
            };

            return new class($name, $id, $onClose) implements McpTransport
            {
                private bool $alive = true;

                /** @param \Closure(string): void $onClose */
                public function __construct(
                    private readonly string $name,
                    public readonly int $id,
                    private readonly \Closure $onClose,
                ) {}

                public function callTool(string $toolName, array $arguments = []): array
                {
                    return ['server' => $this->name, 'tool' => $toolName, 'args' => $arguments];
                }

                public function isAlive(): bool
                {
                    return $this->alive;
                }

                public function close(): void
                {
                    $this->alive = false;
                    ($this->onClose)("{$this->name}:{$this->id}");
                }
            };
        };

        $pool->register('git', static fn (): McpTransport => $factory('git'));
        $pool->register('docs', static fn (): McpTransport => $factory('docs'));
        $pool->register('db', static fn (): McpTransport => $factory('db'));

        $first = $pool->acquire('git');
        $second = $pool->acquire('git');
        $this->assertSame($first, $second);
        $this->assertSame(1, $created);

        $now += 10.0;
        $pool->acquire('docs');
        $this->assertSame(2, $pool->activeCount());

        // Acquiring a third server evicts the oldest ('git').
        $now += 10.0;
        $pool->acquire('db');
        $this->assertSame(['git:1'], $closed);

        // Advancing past idleTimeoutSeconds evicts remaining idle connections.
        $now += 100.0;
        $evicted = $pool->evictIdle();
        $this->assertSame(2, $evicted);
        $this->assertSame(0, $pool->activeCount());
    }
}
