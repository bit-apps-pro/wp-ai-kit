<?php

namespace BitApps\AiKit\Mcp\Server;

use BitApps\AiKit\Tools\ToolContext;

/**
 * A plugin that owns its MCP tools: it lists them and runs calls itself.
 *
 * Used through `McpServer::forHost()`. The kit sends what the host returns as
 * given, so the host is responsible for the tool shape, input checks, rate
 * limits, audit and redaction that `ToolRunner` would otherwise do. The kit does
 * not catch what a host throws: return an `McpHostReply` error for failures.
 */
interface McpHostInterface
{
    /**
     * The finished `tools/list` entries for this caller.
     *
     * @return list<array<string, mixed>>
     */
    public function tools(ToolContext $call): array;

    /**
     * Run one `tools/call` and return a finished CallToolResult or a JSON-RPC error.
     *
     * @param array<string, mixed>|object $arguments
     */
    public function call(string $name, array|object $arguments, McpCallScope $scope): McpHostReply;
}
