<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Agent;

use InvalidArgumentException;

/**
 * Registry of ActivityTool instances exposed to an LLM agent loop.
 */
final class ActivityToolRegistry
{
    /** @var array<string, ActivityTool> */
    private array $tools = [];

    /**
     * @param  list<ActivityTool>  $tools
     */
    public function __construct(array $tools = [])
    {
        foreach ($tools as $tool) {
            $this->register($tool);
        }
    }

    public function register(ActivityTool $tool): void
    {
        if (isset($this->tools[$tool->name])) {
            throw new InvalidArgumentException("ActivityTool [{$tool->name}] is already registered.");
        }

        $this->tools[$tool->name] = $tool;
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    public function get(string $name): ActivityTool
    {
        if (! isset($this->tools[$name])) {
            throw new InvalidArgumentException("ActivityTool [{$name}] is not registered.");
        }

        return $this->tools[$name];
    }

    /**
     * @return list<array{name: string, description: string, input_schema: array<string, mixed>}>
     */
    public function definitions(): array
    {
        return array_values(array_map(
            static fn (ActivityTool $tool): array => $tool->toToolDefinition(),
            $this->tools,
        ));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function dispatch(string $name, array $arguments = []): mixed
    {
        return $this->get($name)->invoke($arguments);
    }
}
