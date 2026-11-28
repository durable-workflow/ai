<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Agent;

use Closure;
use DurableWorkflow\AI\Contracts\V1\ModelDriver;

/**
 * Adapter that turns any PHP callable (for example a Prism, Neuron AI, or
 * Laravel AI SDK bridge) into a ModelDriver.
 */
final class CallableModelDriver implements ModelDriver
{
    /** @var Closure(ModelTurnRequest): ModelTurnResponse */
    private readonly Closure $handler;

    /**
     * @param  callable(ModelTurnRequest): ModelTurnResponse  $handler
     */
    public function __construct(
        private readonly string $driverName,
        callable $handler,
    ) {
        $this->handler = Closure::fromCallable($handler);
    }

    public function name(): string
    {
        return $this->driverName;
    }

    public function complete(ModelTurnRequest $request): ModelTurnResponse
    {
        return ($this->handler)($request);
    }
}
