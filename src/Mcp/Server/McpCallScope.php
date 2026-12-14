<?php

namespace BitApps\AiKit\Mcp\Server;

use BitApps\AiKit\Tools\ToolContext;

/**
 * Facts about one host call, and the server's own way to finish its response.
 *
 * A host that must send the response early (before the request ends) builds it
 * with `complete()`, which gives the same bytes the server would send.
 */
final class McpCallScope
{
    /**
     * @param mixed                                                       $id
     * @param \Closure(mixed, array<string, mixed>): array<string, mixed> $finish
     * @param array<string, mixed>                                        $clientParams
     * @param array<string, mixed>                                        $params
     */
    public function __construct(private $id, private string $revision, private string $method, private ToolContext $toolContext, private \Closure $finish, private array $clientParams = [], private array $params = []) {}

    /**
     * The JSON-RPC request id; null for a notification or an explicit `id: null`.
     *
     * @return mixed
     */
    public function id()
    {
        return $this->id;
    }

    /** The protocol revision already selected for this request. */
    public function revision(): string
    {
        return $this->revision;
    }

    /** The JSON-RPC method of this request. */
    public function method(): string
    {
        return $this->method;
    }

    /** Who is calling. */
    public function toolContext(): ToolContext
    {
        return $this->toolContext;
    }

    /**
     * The client's 2025 `initialize` params from the server's init store; empty with no record, no store or under 2026-07-28.
     *
     * @return array<string, mixed>
     */
    public function clientParams(): array
    {
        return $this->clientParams;
    }

    /**
     * The request's own `params` as decoded, such as `requestState` and `inputResponses`; empty when built without them.
     *
     * @return array<string, mixed>
     */
    public function params(): array
    {
        return $this->params;
    }

    /**
     * The exact JSON-RPC response the server sends for this result.
     *
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    public function complete(array $result): array
    {
        return ($this->finish)($this->id, $result);
    }
}
