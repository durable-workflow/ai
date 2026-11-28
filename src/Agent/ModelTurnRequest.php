<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Agent;

use InvalidArgumentException;

/**
 * Serializable request payload for one durable LLM model turn.
 */
final class ModelTurnRequest
{
    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public readonly array $messages,
        public readonly array $tools = [],
        public readonly ?string $model = null,
        public readonly ?string $system = null,
        public readonly array $options = [],
        public readonly string $operationId = '',
    ) {
        if ($messages === []) {
            throw new InvalidArgumentException('ModelTurnRequest requires at least one message.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'messages' => $this->messages,
            'tools' => $this->tools,
            'model' => $this->model,
            'system' => $this->system,
            'options' => $this->options,
            'operation_id' => $this->operationId,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $messages = is_array($data['messages'] ?? null) ? array_values($data['messages']) : [];
        $tools = is_array($data['tools'] ?? null) ? array_values($data['tools']) : [];
        $options = is_array($data['options'] ?? null) ? $data['options'] : [];

        return new self(
            messages: $messages,
            tools: $tools,
            model: is_string($data['model'] ?? null) && $data['model'] !== '' ? $data['model'] : null,
            system: is_string($data['system'] ?? null) ? $data['system'] : null,
            options: $options,
            operationId: is_string($data['operation_id'] ?? null) ? $data['operation_id'] : '',
        );
    }
}
