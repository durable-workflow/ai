<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Contracts\V1;

use DurableWorkflow\AI\Agent\ModelTurnRequest;
use DurableWorkflow\AI\Agent\ModelTurnResponse;

/**
 * Version 1 contract for durable LLM model turn drivers (Prism, Neuron AI,
 * Laravel AI SDK, or custom adapters).
 */
interface ModelDriver
{
    public function name(): string;

    public function complete(ModelTurnRequest $request): ModelTurnResponse;
}
