<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Laravel;

use DurableWorkflow\AI\Contracts\V1\ModelDriver;
use DurableWorkflow\AI\Exceptions\SandboxConfigurationException;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;

/**
 * Laravel-style manager for pluggable LLM model drivers (Prism, Neuron AI,
 * Laravel AI SDK, or custom adapters).
 */
final class ModelManager
{
    /**
     * @var array<string, callable(Container, array<string, mixed>): ModelDriver>
     */
    private array $factories = [];

    /**
     * @var array<string, ModelDriver>
     */
    private array $resolved = [];

    public function __construct(
        private readonly Container $container,
        private readonly ConfigRepository $config,
    ) {}

    public function defaultDriver(): string
    {
        return (string) $this->config->get('durable-workflow-ai.models.default', 'default');
    }

    public function driver(?string $name = null): ModelDriver
    {
        $name ??= $this->defaultDriver();

        if (isset($this->resolved[$name])) {
            return $this->resolved[$name];
        }

        if (! isset($this->factories[$name])) {
            throw new SandboxConfigurationException(
                "Model driver [{$name}] is not registered. Register it via ModelManager::extend().",
            );
        }

        $driverConfig = $this->config->get("durable-workflow-ai.models.drivers.{$name}", []);
        $driver = ($this->factories[$name])(
            $this->container,
            is_array($driverConfig) ? $driverConfig : [],
        );

        if ($driver->name() !== $name) {
            throw new SandboxConfigurationException(
                "Model driver registration [{$name}] returned driver [{$driver->name()}].",
            );
        }

        return $this->resolved[$name] = $driver;
    }

    /**
     * @param  callable(Container, array<string, mixed>): ModelDriver  $factory
     */
    public function extend(string $name, callable $factory): void
    {
        $this->factories[$name] = $factory;
        unset($this->resolved[$name]);
    }
}
