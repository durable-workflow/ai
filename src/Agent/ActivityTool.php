<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Agent;

use Closure;
use InvalidArgumentException;
use ReflectionClass;
use Workflow\V2\Activity;
use Workflow\V2\Support\ActivityOptions;

use function Workflow\V2\activity;

/**
 * Exposes any Durable Workflow V2 Activity as an LLM-callable tool (mirroring
 * Temporal's activity_as_tool), preserving durable activity dispatch and replay
 * safety inside workflow code.
 */
final class ActivityTool
{
    /** @var (Closure(array<string, mixed>): array<int|string, mixed>)|null */
    private readonly ?Closure $argumentMapper;

    /**
     * @param  class-string<Activity>  $activityClass
     * @param  array<string, mixed>  $inputSchema
     * @param  (callable(array<string, mixed>): array<int|string, mixed>)|null  $argumentMapper
     */
    public function __construct(
        public readonly string $name,
        public readonly string $activityClass,
        public readonly string $description = '',
        public readonly array $inputSchema = ['type' => 'object', 'properties' => []],
        ?callable $argumentMapper = null,
        public readonly ?ActivityOptions $options = null,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('ActivityTool name must not be empty.');
        }

        if (! is_subclass_of($activityClass, Activity::class)
            || ! (new ReflectionClass($activityClass))->isInstantiable()
            || ! method_exists($activityClass, 'handle')) {
            throw new InvalidArgumentException(
                "ActivityTool [{$name}] requires a concrete [".Activity::class."] subclass with a handle() method; [{$activityClass}] given.",
            );
        }

        $this->argumentMapper = $argumentMapper !== null
            ? Closure::fromCallable($argumentMapper)
            : null;
    }

    /**
     * @return array{name: string, description: string, input_schema: array<string, mixed>}
     */
    public function toToolDefinition(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'input_schema' => $this->inputSchema,
        ];
    }

    /**
     * Dispatch the wrapped activity durably from workflow code.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function invoke(array $arguments = []): mixed
    {
        $callArguments = $this->argumentMapper !== null
            ? array_values(($this->argumentMapper)($arguments))
            : [$arguments];

        if ($this->options !== null) {
            return activity($this->activityClass, $this->options, ...$callArguments);
        }

        return activity($this->activityClass, ...$callArguments);
    }
}
