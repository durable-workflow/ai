<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Tests\Feature;

use DurableWorkflow\AI\Activities\DeleteSnapshotActivity;
use DurableWorkflow\AI\Activities\DestroySandboxActivity;
use DurableWorkflow\AI\Activities\ProvisionSandboxActivity;
use DurableWorkflow\AI\Activities\RestoreSandboxActivity;
use DurableWorkflow\AI\Activities\SnapshotSandboxActivity;
use DurableWorkflow\AI\Tests\TestCase;
use DurableWorkflow\AI\Workflows\ApprovalDecision;
use DurableWorkflow\AI\Workflows\Concerns\CompactsAgentHistory;
use DurableWorkflow\AI\Workflows\Concerns\HandlesApprovalGates;
use DurableWorkflow\AI\Workflows\Concerns\ManagesIdleSandbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Workflow\V2\Workflow;
use Workflow\V2\WorkflowStub;

use function Workflow\V2\activity;

final class WorkflowLifecycleConcernsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_approval_gate_pauses_exposes_pending_query_and_resumes_on_approval_or_denial(): void
    {
        WorkflowStub::fake();

        $approvedWorkflow = WorkflowStub::make(ApprovalGateTestWorkflow::class);
        $approvedWorkflow->start('req-1', 'rm -rf /tmp/cache');

        $this->assertTrue($approvedWorkflow->refresh()->running());
        $pending = $approvedWorkflow->query('pendingApproval');
        $this->assertSame('req-1', $pending['request_id']);
        $this->assertSame('rm -rf /tmp/cache', $pending['action']);

        $approvedWorkflow->update('submitApproval', 'req-1', true, 'alice', 'verified safe');
        WorkflowStub::runReadyTasks();

        $output = $approvedWorkflow->refresh()->output();
        $this->assertTrue($approvedWorkflow->completed());
        $this->assertSame(ApprovalDecision::STATUS_APPROVED, $output['status']);
        $this->assertTrue($output['approved']);
        $this->assertSame('alice', $output['approver']);

        $deniedWorkflow = WorkflowStub::make(ApprovalGateTestWorkflow::class);
        $deniedWorkflow->start('req-2', 'drop database');
        $deniedWorkflow->update('submitApproval', 'req-2', false, 'bob', 'too risky');
        WorkflowStub::runReadyTasks();

        $deniedOutput = $deniedWorkflow->refresh()->output();
        $this->assertTrue($deniedWorkflow->completed());
        $this->assertSame(ApprovalDecision::STATUS_DENIED, $deniedOutput['status']);
        $this->assertFalse($deniedOutput['approved']);
    }

    public function test_approval_gate_times_out_when_no_decision_arrives(): void
    {
        WorkflowStub::fake();
        Carbon::setTestNow(Carbon::parse('2026-11-28 14:00:00'));

        $workflow = WorkflowStub::make(ApprovalGateTestWorkflow::class);
        $workflow->start('req-timeout', 'dangerous-op', 60);
        $this->assertTrue($workflow->refresh()->running());

        Carbon::setTestNow(Carbon::parse('2026-11-28 14:02:00'));
        WorkflowStub::runReadyTasks();

        $output = $workflow->refresh()->output();
        $this->assertTrue($workflow->completed());
        $this->assertSame(ApprovalDecision::STATUS_TIMED_OUT, $output['status']);
        $this->assertFalse($output['approved']);
    }

    public function test_idle_sandbox_snapshots_and_destroys_on_timeout_then_restores_on_next_message(): void
    {
        WorkflowStub::fake();
        Carbon::setTestNow(Carbon::parse('2026-11-28 14:00:00'));

        $events = [];
        WorkflowStub::mock(ProvisionSandboxActivity::class, function () use (&$events): array {
            $events[] = 'provision';

            return ['id' => 'sbx-1', 'provider' => 'local', 'metadata' => []];
        });
        WorkflowStub::mock(SnapshotSandboxActivity::class, function ($context, array $handle, string $opId) use (&$events): string {
            $events[] = "snapshot:{$handle['id']}:{$opId}";

            return 'snap-idle-1';
        });
        WorkflowStub::mock(DestroySandboxActivity::class, function ($context, array $handle) use (&$events): bool {
            $events[] = "destroy:{$handle['id']}";

            return true;
        });
        WorkflowStub::mock(RestoreSandboxActivity::class, function ($context, string $snapshotId) use (&$events): array {
            $events[] = "restore:{$snapshotId}";

            return ['id' => 'sbx-restored', 'provider' => 'local', 'metadata' => []];
        });
        WorkflowStub::mock(DeleteSnapshotActivity::class, true);

        $workflow = WorkflowStub::make(IdleSandboxTestWorkflow::class);
        $workflow->start(30);
        $this->assertTrue($workflow->refresh()->running());

        // Advance past idle timeout -> triggers snapshot + destroy of idle sandbox.
        Carbon::setTestNow(Carbon::parse('2026-11-28 14:01:00'));
        WorkflowStub::runReadyTasks();
        $this->assertTrue($workflow->refresh()->running());

        // Send a new user message + close session -> restores from snapshot, processes message, completes.
        $workflow->update('receiveUserMessage', 'continue building');
        $workflow->update('closeSession');
        WorkflowStub::runReadyTasks();

        $output = $workflow->refresh()->output();
        $this->assertTrue($workflow->completed());
        $this->assertSame([
            'provision',
            'snapshot:sbx-1:idle-snap-1',
            'destroy:sbx-1',
            'restore:snap-idle-1',
        ], $events);
        $this->assertSame(['continue building'], $output['messages']);
        $this->assertSame('sbx-restored', $output['final_sandbox_id']);
    }

    public function test_compacts_agent_history_and_continues_as_new(): void
    {
        WorkflowStub::fake();

        $workflow = WorkflowStub::make(CompactingAgentTestWorkflow::class);
        $workflow->start([
            'turn' => 1,
            'messages' => [
                ['role' => 'system', 'content' => 'System prompt'],
                ['role' => 'user', 'content' => 'msg-1'],
                ['role' => 'assistant', 'content' => 'reply-1'],
                ['role' => 'user', 'content' => 'msg-2'],
            ],
            'compacted_once' => false,
        ]);

        $output = $workflow->refresh()->output();
        $this->assertTrue($workflow->completed());
        $this->assertTrue($output['compacted_once']);
        $this->assertSame(2, $output['turn']);
        $this->assertSame('System prompt', $output['messages'][0]['content']);
        $this->assertTrue($output['messages'][1]['compacted']);
        $this->assertSame('msg-2', $output['messages'][2]['content']);
    }

    public function test_multi_cycle_compaction_replaces_prior_compacted_summary(): void
    {
        $helper = new class
        {
            use CompactsAgentHistory;

            /**
             * @param  list<array<string, mixed>>  $messages
             * @return list<array<string, mixed>>
             */
            public function compact(array $messages, int $retainTail, ?string $summary): array
            {
                return $this->compactMessages($messages, $retainTail, $summary);
            }
        };

        $first = $helper->compact([
            ['role' => 'system', 'content' => 'Base system'],
            ['role' => 'user', 'content' => 'turn 1'],
            ['role' => 'assistant', 'content' => 'reply 1'],
        ], 1, 'Summary 1');

        $second = $helper->compact([
            ...$first,
            ['role' => 'user', 'content' => 'turn 2'],
        ], 1, 'Summary 2');

        $this->assertCount(3, $second);
        $this->assertSame('Base system', $second[0]['content']);
        $this->assertSame('Summary 2', $second[1]['content']);
        $this->assertSame('turn 2', $second[2]['content']);
    }
}

final class ApprovalGateTestWorkflow extends Workflow
{
    use HandlesApprovalGates;

    /**
     * @return array{request_id: string, status: string, approved: bool, approver: ?string, reason: ?string}
     */
    public function handle(string $requestId, string $action, ?int $timeoutSeconds = null): array
    {
        return $this->awaitApproval(
            requestId: $requestId,
            action: $action,
            context: ['command' => $action],
            timeoutSeconds: $timeoutSeconds,
        )->toArray();
    }
}

final class IdleSandboxTestWorkflow extends Workflow
{
    use ManagesIdleSandbox;

    /**
     * @return array{messages: list<string>, final_sandbox_id: ?string}
     */
    public function handle(int $idleTimeoutSeconds): array
    {
        $handle = activity(ProvisionSandboxActivity::class, 'local');
        $latestSnapshot = null;
        $received = [];
        $turn = 0;

        while (true) {
            $turn++;
            $message = $this->awaitNextMessageOrIdleSnapshot(
                handle: $handle,
                latestSnapshot: $latestSnapshot,
                providerName: 'local',
                idleTimeoutSeconds: $idleTimeoutSeconds,
                snapshotOperationId: "idle-snap-{$turn}",
            );

            if ($message === null) {
                break;
            }

            $received[] = $message['content'];
        }

        return [
            'messages' => $received,
            'final_sandbox_id' => is_string($handle['id'] ?? null) ? $handle['id'] : null,
        ];
    }
}

final class CompactingAgentTestWorkflow extends Workflow
{
    use CompactsAgentHistory;

    /**
     * @param  array{turn: int, messages: list<array<string, mixed>>, compacted_once: bool}  $state
     * @return array{turn: int, messages: list<array<string, mixed>>, compacted_once: bool}
     */
    public function handle(array $state): array
    {
        if (! $state['compacted_once'] && $this->shouldCompactHistory($state['turn'], maxTurnsPerRun: 1)) {
            $compacted = $this->compactMessages(
                $state['messages'],
                retainTail: 1,
                summary: 'Compacted earlier turns.',
            );

            return $this->continueAgentAsNew([
                'turn' => $state['turn'] + 1,
                'messages' => $compacted,
                'compacted_once' => true,
            ]);
        }

        return $state;
    }
}
