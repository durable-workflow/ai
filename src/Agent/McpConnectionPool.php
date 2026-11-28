<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Agent;

use Closure;
use DurableWorkflow\AI\Contracts\V1\McpTransport;
use DurableWorkflow\AI\Exceptions\SandboxConfigurationException;
use InvalidArgumentException;
use Throwable;

/**
 * Worker-side connection pool for MCP server transports with idle-timeout
 * eviction and bounded pool size.
 */
final class McpConnectionPool
{
    /** @var array<string, Closure(): McpTransport> */
    private array $factories = [];

    /** @var array<string, array{transport: McpTransport, last_used: float}> */
    private array $connections = [];

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param  (callable(): float)|null  $clock
     */
    public function __construct(
        private readonly int $idleTimeoutSeconds = 300,
        private readonly int $maxConnections = 16,
        ?callable $clock = null,
    ) {
        if ($idleTimeoutSeconds < 1 || $maxConnections < 1) {
            throw new InvalidArgumentException('McpConnectionPool requires positive idleTimeoutSeconds and maxConnections.');
        }

        $this->clock = $clock !== null
            ? Closure::fromCallable($clock)
            : static fn (): float => microtime(true);
    }

    /**
     * @param  callable(): McpTransport  $factory
     */
    public function register(string $server, callable $factory): void
    {
        if (trim($server) === '') {
            throw new InvalidArgumentException('MCP server name must not be empty.');
        }

        $this->close($server);
        $this->factories[$server] = Closure::fromCallable($factory);
    }

    public function acquire(string $server): McpTransport
    {
        $this->evictIdle();
        $now = ($this->clock)();

        if (isset($this->connections[$server])) {
            $entry = $this->connections[$server];

            if (self::transportIsAlive($entry['transport'])) {
                $this->connections[$server]['last_used'] = $now;

                return $entry['transport'];
            }

            $this->close($server);
        }

        if (! isset($this->factories[$server])) {
            throw new SandboxConfigurationException(
                "MCP server [{$server}] is not registered in McpConnectionPool.",
            );
        }

        $this->evictOldestIfFull();
        $transport = ($this->factories[$server])();
        $this->connections[$server] = [
            'transport' => $transport,
            'last_used' => $now,
        ];

        return $transport;
    }

    public function evictIdle(): int
    {
        $now = ($this->clock)();
        $evicted = 0;

        foreach ($this->connections as $server => $entry) {
            if (($now - $entry['last_used']) >= $this->idleTimeoutSeconds || ! self::transportIsAlive($entry['transport'])) {
                $this->close($server);
                $evicted++;
            }
        }

        return $evicted;
    }

    public function close(string $server): void
    {
        if (! isset($this->connections[$server])) {
            return;
        }

        $transport = $this->connections[$server]['transport'];
        unset($this->connections[$server]);

        try {
            $transport->close();
        } catch (Throwable) {
            // Best-effort cleanup; never mask caller failures or abort pool eviction.
        }
    }

    public function closeAll(): void
    {
        foreach (array_keys($this->connections) as $server) {
            $this->close($server);
        }
    }

    public function activeCount(): int
    {
        return count($this->connections);
    }

    private function evictOldestIfFull(): void
    {
        if (count($this->connections) < $this->maxConnections) {
            return;
        }

        $oldestServer = null;
        $oldestTimestamp = INF;

        foreach ($this->connections as $server => $entry) {
            if ($entry['last_used'] < $oldestTimestamp) {
                $oldestTimestamp = $entry['last_used'];
                $oldestServer = $server;
            }
        }

        if ($oldestServer !== null) {
            $this->close($oldestServer);
        }
    }

    private static function transportIsAlive(McpTransport $transport): bool
    {
        try {
            return $transport->isAlive();
        } catch (Throwable) {
            return false;
        }
    }
}
