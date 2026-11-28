<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Workflows\Concerns;

use InvalidArgumentException;

use function Workflow\V2\continueAsNew;

/**
 * History compaction and continueAsNew helpers for long-running multi-turn
 * agent workflows so event history stays bounded.
 */
trait CompactsAgentHistory
{
    protected function shouldCompactHistory(
        int $turnCount,
        int $maxTurnsPerRun = 50,
        ?int $messageCount = null,
        int $maxMessagesPerRun = 100,
    ): bool {
        if ($maxTurnsPerRun < 1 || $maxMessagesPerRun < 1) {
            throw new InvalidArgumentException('Compaction thresholds must be at least 1.');
        }

        if ($turnCount >= $maxTurnsPerRun) {
            return true;
        }

        return $messageCount !== null && $messageCount >= $maxMessagesPerRun;
    }

    /**
     * Compact a conversation transcript deterministically by preserving leading
     * system messages, optionally prepending a summary message, and retaining
     * the most recent $retainTail messages.
     *
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    protected function compactMessages(
        array $messages,
        int $retainTail = 10,
        ?string $summary = null,
    ): array {
        if ($retainTail < 0) {
            throw new InvalidArgumentException('retainTail must be non-negative.');
        }

        $systemMessages = [];
        $nonSystem = [];
        $replaceCompacted = $summary !== null && trim($summary) !== '';

        foreach ($messages as $message) {
            if ($replaceCompacted && ($message['compacted'] ?? false) === true) {
                continue;
            }

            if (($message['role'] ?? null) === 'system' && $nonSystem === []) {
                $systemMessages[] = $message;

                continue;
            }

            $nonSystem[] = $message;
        }

        $tail = $retainTail === 0 ? [] : array_slice($nonSystem, -$retainTail);
        $compacted = $systemMessages;

        if ($replaceCompacted) {
            $compacted[] = [
                'role' => 'system',
                'content' => $summary,
                'compacted' => true,
            ];
        }

        return [...$compacted, ...$tail];
    }

    /**
     * Continue the current agent workflow as a fresh run carrying forward
     * compacted state (for example compacted messages and latest_snapshot).
     *
     * @param  array<string, mixed>  $compactedState
     */
    protected function continueAgentAsNew(array $compactedState, mixed ...$extraArguments): mixed
    {
        return continueAsNew($compactedState, ...$extraArguments);
    }
}
