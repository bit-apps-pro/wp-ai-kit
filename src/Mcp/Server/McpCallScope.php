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
     */
    public function __construct(private $id, private string $revision, private string $method, private ToolContext $toolContext, private \Closure $finish, private bool $notification = false) {}

    /**
     * The JSON-RPC request id; null for a notification or an explicit `id: null`.
     *
     * @return mixed
     */
    public function id()
    {
        return $this->id;
    }

    /** Whether the request has no `id`: the server sends no response body, so the host must not either. */
    public function isNotification(): bool
    {
        return $this->notification;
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
