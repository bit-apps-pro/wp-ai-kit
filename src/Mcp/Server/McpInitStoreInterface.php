<?php

namespace BitApps\AiKit\Mcp\Server;

/**
 * Keeps the params of a client's 2025 `initialize` for its later requests, with no wire session.
 *
 * Host mode only, set through `McpServerOptions` `initStore` together with a
 * `revisionSelector`. The server never calls it for 2026-07-28 messages: those
 * carry their own capabilities in `_meta`.
 */
interface McpInitStoreInterface
{
    /**
     * Keep the params of a successful 2025 `initialize`; an error reply replaces its response.
     *
     * @param array<string, mixed> $params the request's params as received
     *
     * @return null|McpHostReply null, or an `McpHostReply::error()` to send instead
     */
    public function remember(array $params): ?McpHostReply;

    /** The kept record for this client, or null; called once per 2025 message other than `initialize`. */
    public function recall(): ?McpInitRecord;

    /** Whether a 2025 message other than `initialize` is refused while there is no record. */
    public function requiresInitialize(): bool;
}
