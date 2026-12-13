<?php

namespace BitApps\AiKit\Mcp\Server;

/**
 * The params a client sent in its last successful 2025 `initialize`, as an init store keeps them.
 */
final class McpInitRecord
{
    /**
     * @param null|string          $sessionId the host's id for this record, null when it has none
     * @param array<string, mixed> $params    the `initialize` params
     */
    public function __construct(private ?string $sessionId, private array $params) {}

    /** The host's id for this record, or null. */
    public function sessionId(): ?string
    {
        return $this->sessionId;
    }

    /**
     * The `initialize` params.
     *
     * @return array<string, mixed>
     */
    public function params(): array
    {
        return $this->params;
    }
}
