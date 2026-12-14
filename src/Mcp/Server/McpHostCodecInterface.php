<?php

namespace BitApps\AiKit\Mcp\Server;

/**
 * A host plugin's own wire codec: it decodes, validates and shapes messages
 * (for example against a JSON Schema of MCP), while the kit stays array-based.
 *
 * Set through `McpServerOptions` on a host server. The transport passes each
 * raw HTTP body to `decode()`; the server calls `validate()` on every routed
 * request before its method runs and `projectResult()` on every result, the
 * host's and the kit's own, inside the one finishing path (so
 * `McpCallScope::complete()` gives the same bytes). Errors are never projected.
 * A codec refuses a result by returning an error reply from `projectResult()`.
 * The kit does not catch what a codec throws.
 */
interface McpHostCodecInterface
{
    /**
     * The decoded body: one message, a list of messages for a batch, or a JSON-RPC error to send as given.
     *
     * Messages are arrays, except that an empty JSON object at `params._meta` `io.modelcontextprotocol/clientCapabilities`
     * stays a `\stdClass`, so the `RevisionSelector` can refuse a JSON `[]` there.
     * An error reply may carry the request id as the fourth argument of `McpHostReply::error()`; without one it answers `null`.
     *
     * @return array<int|string, mixed>|McpHostReply an error reply only
     */
    public function decode(string $raw): array|McpHostReply;

    /**
     * Null when the request may run, or the JSON-RPC error to send instead.
     *
     * `$params` is `[]` when missing or not an array, so a bad `params` type is refused in `decode()`.
     *
     * @param array<string, mixed> $params
     *
     * @return null|McpHostReply an error reply only
     */
    public function validate(string $method, array $params, string $revision): ?McpHostReply;

    /**
     * The result as it is sent, or an error reply that refuses it: the server answers that error with the request id.
     *
     * An empty array is sent as `{}`, since an MCP result is always an object.
     * With a `revisionSelector`, `$result` already carries the `ResultDecorator` fields of its revision.
     *
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>|McpHostReply an error reply to refuse the result
     */
    public function projectResult(string $method, string $revision, array $result): array|McpHostReply;
}
