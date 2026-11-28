<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Agent;

/**
 * Serializable response payload recorded in workflow history for one LLM turn.
 */
final class ModelTurnResponse
{
    /**
     * @param  list<array{id: string, name: string, arguments: array<string, mixed>}>  $toolCalls
     * @param  array<string, int>  $usage
     */
    public function __construct(
        public readonly string $content = '',
        public readonly array $toolCalls = [],
        public readonly string $stopReason = 'stop',
        public readonly array $usage = [],
        public readonly ?string $model = null,
    ) {}

    public function hasToolCalls(): bool
    {
        return $this->toolCalls !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'content' => $this->content,
            'tool_calls' => $this->toolCalls,
            'stop_reason' => $this->stopReason,
            'usage' => $this->usage,
            'model' => $this->model,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $toolCalls = [];

        if (is_array($data['tool_calls'] ?? null)) {
            foreach ($data['tool_calls'] as $call) {
                if (! is_array($call)) {
                    continue;
                }

                $toolCalls[] = [
                    'id' => (string) ($call['id'] ?? ''),
                    'name' => (string) ($call['name'] ?? ''),
                    'arguments' => is_array($call['arguments'] ?? null) ? $call['arguments'] : [],
                ];
            }
        }

        $usage = [];

        if (is_array($data['usage'] ?? null)) {
            foreach ($data['usage'] as $key => $value) {
                if (is_string($key) && is_numeric($value)) {
                    $usage[$key] = (int) $value;
                }
            }
        }

        return new self(
            content: (string) ($data['content'] ?? ''),
            toolCalls: $toolCalls,
            stopReason: (string) ($data['stop_reason'] ?? 'stop'),
            usage: $usage,
            model: is_string($data['model'] ?? null) && $data['model'] !== '' ? $data['model'] : null,
        );
    }
}
