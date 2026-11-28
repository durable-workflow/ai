<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Contracts\V1;

/**
 * Worker-side MCP server transport managed by McpConnectionPool.
 */
interface McpTransport
{
    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function callTool(string $toolName, array $arguments = []): array;

    public function isAlive(): bool;

    public function close(): void;
}
