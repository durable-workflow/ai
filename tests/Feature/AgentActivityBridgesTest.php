<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Tests\Feature;

use DurableWorkflow\AI\Activities\Agent\CallMcpToolActivity;
use DurableWorkflow\AI\Activities\Agent\CallModelActivity;
use DurableWorkflow\AI\Agent\ActivityTool;
use DurableWorkflow\AI\Agent\ActivityToolRegistry;
use DurableWorkflow\AI\Agent\CallableModelDriver;
use DurableWorkflow\AI\Agent\McpConnectionPool;
use DurableWorkflow\AI\Agent\ModelTurnRequest;
use DurableWorkflow\AI\Agent\ModelTurnResponse;
use DurableWorkflow\AI\Contracts\V1\McpTransport;
use DurableWorkflow\AI\Exceptions\AgentExecutionException;
use DurableWorkflow\AI\Laravel\ModelManager;
use DurableWorkflow\AI\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Workflow\Exceptions\NonRetryableException;
use Workflow\V2\Activity;
use Workflow\V2\Workflow;
use Workflow\V2\WorkflowStub;

use function Workflow\V2\activity;

final class AgentActivityBridgesTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_provider_registers_model_manager_and_mcp_pool(): void
    {
        $this->assertInstanceOf(ModelManager::class, app(ModelManager::class));
        $this->assertInstanceOf(McpConnectionPool::class, app(McpConnectionPool::class));
    }

    public function test_call_model_activity_checkpoints_turns_and_redacts_secrets(): void
    {
        $calls = 0;
        app(ModelManager::class)->extend('fake-llm', static function () use (&$calls): CallableModelDriver {
            return new CallableModelDriver(
                'fake-llm',
                static function (ModelTurnRequest $request) use (&$calls): ModelTurnResponse {
                    $calls++;

                    return new ModelTurnResponse(
                        content: 'Using token sk-proj-1234567890abcdefghij',
                        toolCalls: [],
                        stopReason: 'stop',
                        usage: ['prompt_tokens' => 42, 'completion_tokens' => 10],
                        model: $request->model ?? 'fake-1',
                    );
                },
            );
        });

        $result = (new CallModelActivity)->handle(
            (new ModelTurnRequest(messages: [['role' => 'user', 'content' => 'hi']]))->toArray(),
            'fake-llm',
        );

        $this->assertSame(1, $calls);
        $this->assertSame('Using token [REDACTED]', $result['content']);
        $this->assertSame(['prompt_tokens' => 42, 'completion_tokens' => 10], $result['usage']);
    }

    public function test_call_mcp_tool_activity_executes_pooled_tool_and_redacts_output(): void
    {
        app(McpConnectionPool::class)->register('docs', static fn (): McpTransport => new class implements McpTransport
        {
            public function callTool(string $toolName, array $arguments = []): array
            {
                return [
                    'tool' => $toolName,
                    'query' => $arguments['q'] ?? '',
                    'api_key' => 'secret-should-be-masked',
                    'body' => 'Bearer abc.def.ghi',
                ];
            }

            public function isAlive(): bool
            {
                return true;
            }

            public function close(): void {}
        });

        $result = (new CallMcpToolActivity)->handle('docs', 'search', ['q' => 'durable']);

        $this->assertSame('search', $result['tool']);
        $this->assertSame('durable', $result['query']);
        $this->assertSame('[REDACTED]', $result['api_key']);
        $this->assertSame('[REDACTED]', $result['body']);
    }

    public function test_unregistered_model_driver_and_mcp_server_fail_as_non_retryable(): void
    {
        try {
            (new CallModelActivity)->handle(
                (new ModelTurnRequest(messages: [['role' => 'user', 'content' => 'hi']]))->toArray(),
                'missing-driver',
            );
            $this->fail('Expected NonRetryableException for missing model driver.');
        } catch (NonRetryableException $exception) {
            $this->assertStringContainsString('missing-driver', $exception->getMessage());
        }

        $this->expectException(NonRetryableException::class);
        $this->expectExceptionMessage('missing-mcp');

        (new CallMcpToolActivity)->handle('missing-mcp', 'ping');
    }

    public function test_activity_tool_dispatches_durably_inside_agent_workflow(): void
    {
        WorkflowStub::fake();
        $turns = 0;

        app(ModelManager::class)->extend('agent-test', static function () use (&$turns): CallableModelDriver {
            return new CallableModelDriver(
                'agent-test',
                static function (ModelTurnRequest $request) use (&$turns): ModelTurnResponse {
                    $turns++;

                    if ($turns === 1) {
                        return new ModelTurnResponse(
                            content: 'Calling add tool.',
                            toolCalls: [[
                                'id' => 'tc-1',
                                'name' => 'add_numbers',
                                'arguments' => ['a' => 7, 'b' => 5],
                            ]],
                            stopReason: 'tool_use',
                        );
                    }

                    $lastMessage = $request->messages[array_key_last($request->messages)]['content'] ?? '';

                    return new ModelTurnResponse(
                        content: "Result is {$lastMessage}",
                        stopReason: 'stop',
                    );
                },
            );
        });

        $workflow = WorkflowStub::make(SampleAgentLoopWorkflow::class);
        $workflow->start('What is 7 + 5?');
        $output = $workflow->refresh()->output();

        $this->assertTrue($workflow->completed());
        $this->assertSame(2, $turns);
        $this->assertSame('Result is 12', $output);
    }

    public function test_call_mcp_tool_activity_redacts_errors_even_when_transport_close_throws(): void
    {
        app(McpConnectionPool::class)->register('flaky', static fn (): McpTransport => new class implements McpTransport
        {
            public function callTool(string $toolName, array $arguments = []): array
            {
                throw new RuntimeException('upstream failed with Bearer secret.token.value');
            }

            public function isAlive(): bool
            {
                return true;
            }

            public function close(): void
            {
                throw new RuntimeException('close also failed');
            }
        });

        try {
            (new CallMcpToolActivity)->handle('flaky', 'run');
            $this->fail('Expected AgentExecutionException.');
        } catch (AgentExecutionException $exception) {
            $this->assertStringContainsString('[REDACTED]', $exception->getMessage());
            $this->assertStringNotContainsString('secret.token.value', $exception->getMessage());
        }
    }

    public function test_call_model_activity_clamps_tool_call_arguments_and_preserves_non_retryable_errors(): void
    {
        app(ModelManager::class)->extend('clamp-llm', static fn (): CallableModelDriver => new CallableModelDriver(
            'clamp-llm',
            static fn (): ModelTurnResponse => new ModelTurnResponse(
                content: 'ok',
                toolCalls: [[
                    'id' => 'tc-1',
                    'name' => 'write',
                    'arguments' => ['contents' => str_repeat('Z', 100)],
                ]],
            ),
        ));

        $result = (new CallModelActivity)->handle(
            (new ModelTurnRequest(messages: [['role' => 'user', 'content' => 'write']]))->toArray(),
            'clamp-llm',
            maxOutputBytes: 40,
        );

        $this->assertSame(40, strlen($result['tool_calls'][0]['arguments']['contents']));
        $this->assertStringEndsWith('...[TRUNCATED]...', $result['tool_calls'][0]['arguments']['contents']);
    }
}

final class AddNumbersActivity extends Activity
{
    public function handle(int $a, int $b): int
    {
        return $a + $b;
    }
}

final class SampleAgentLoopWorkflow extends Workflow
{
    public function handle(string $prompt): string
    {
        $registry = new ActivityToolRegistry([
            new ActivityTool(
                name: 'add_numbers',
                activityClass: AddNumbersActivity::class,
                description: 'Add two integers',
                inputSchema: [
                    'type' => 'object',
                    'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']],
                    'required' => ['a', 'b'],
                ],
                argumentMapper: static fn (array $args): array => [(int) $args['a'], (int) $args['b']],
            ),
        ]);

        $messages = [['role' => 'user', 'content' => $prompt]];

        $firstTurn = ModelTurnResponse::fromArray(activity(
            CallModelActivity::class,
            (new ModelTurnRequest(messages: $messages, tools: $registry->definitions()))->toArray(),
            'agent-test',
        ));

        foreach ($firstTurn->toolCalls as $call) {
            $toolOutput = $registry->dispatch($call['name'], $call['arguments']);
            $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => (string) $toolOutput];
        }

        $finalTurn = ModelTurnResponse::fromArray(activity(
            CallModelActivity::class,
            (new ModelTurnRequest(messages: $messages, tools: $registry->definitions()))->toArray(),
            'agent-test',
        ));

        return $finalTurn->content;
    }
}
