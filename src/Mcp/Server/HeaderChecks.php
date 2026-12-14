<?php

namespace BitApps\AiKit\Mcp\Server;

/**
 * The MCP 2026-07-28 HTTP envelope header checks: `MCP-Protocol-Version`, `Mcp-Method` and `Mcp-Name`.
 *
 * The protocol header must be 2026-07-28 and equal any `_meta` protocol version;
 * `Mcp-Method` must be the body method in printable ASCII; for tools/call and
 * prompts/get `Mcp-Name` must be `params.name`, for resources/read `params.uri`,
 * plain or in the `=?base64?…?=` form. Pure and stateless; the server runs it on
 * HTTP 2026-07-28 messages only, after the revision is selected and before the
 * `_meta` check. `x-mcp-header` argument mirrors are not checked.
 *
 * @internal
 */
final class HeaderChecks
{
    /** MCP error code for a header that does not match the request body. */
    public const HEADER_MISMATCH = -32020;

    public const PROTOCOL_MESSAGE = 'Header mismatch: MCP-Protocol-Version is missing or does not match the request metadata';

    public const BODY_PROTOCOL_MESSAGE = 'Header mismatch: MCP-Protocol-Version does not match the request body';

    public const METHOD_MESSAGE = 'Header mismatch: Mcp-Method is missing or does not match the request body';

    public const NAME_MESSAGE = 'Header mismatch: Mcp-Name is missing or does not match the request body';

    /** The params field `Mcp-Name` mirrors, per method. */
    private const NAME_FIELDS = ['tools/call' => 'name', 'prompts/get' => 'name', 'resources/read' => 'uri'];

    private const BASE64_PREFIX = '=?base64?';

    private const BASE64_SUFFIX = '?=';

    /**
     * Null when the headers match a 2026-07-28 message, else the -32020 error.
     *
     * @param array<string, mixed> $message one JSON-RPC message with a string `method`
     * @param array<string, mixed> $headers lower-case header names to values
     *
     * @return null|McpHostReply an error reply only
     */
    public static function refusal(array $message, array $headers): ?McpHostReply
    {
        $params = \is_array($message['params'] ?? null) ? $message['params'] : [];
        $protocol = $headers['mcp-protocol-version'] ?? null;

        if (RevisionSelector::REVISION_2026_07_28 !== $protocol) {
            return self::mismatch(self::PROTOCOL_MESSAGE);
        }

        $meta = \is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        $bodyRevision = $meta[RevisionSelector::META_PROTOCOL_VERSION] ?? null;
        if (\is_string($bodyRevision) && $protocol !== $bodyRevision) {
            return self::mismatch(self::BODY_PROTOCOL_MESSAGE);
        }

        if (self::plain($headers['mcp-method'] ?? null) !== $message['method']) {
            return self::mismatch(self::METHOD_MESSAGE);
        }

        $nameField = self::NAME_FIELDS[$message['method']] ?? null;
        if (null === $nameField) {
            return null;
        }

        $name = self::decode($headers['mcp-name'] ?? null);

        return null === $name || ($params[$nameField] ?? null) !== $name ? self::mismatch(self::NAME_MESSAGE) : null;
    }

    /** The -32020 error with a message. */
    private static function mismatch(string $message): McpHostReply
    {
        return McpHostReply::error(self::HEADER_MISMATCH, $message);
    }

    /** A plain value, or the bytes of the `=?base64?…?=` form; null for a missing or invalid value. */
    private static function decode(mixed $value): ?string
    {
        if (!\is_string($value) || !str_starts_with($value, self::BASE64_PREFIX) || !str_ends_with($value, self::BASE64_SUFFIX)) {
            return self::plain($value);
        }

        $decoded = base64_decode(substr($value, \strlen(self::BASE64_PREFIX), -\strlen(self::BASE64_SUFFIX)), true);

        return false === $decoded ? null : $decoded;
    }

    /** The value when it is printable ASCII only, else null. */
    private static function plain(mixed $value): ?string
    {
        return \is_string($value) && 1 === preg_match('/^[\x20-\x7E]*$/D', $value) ? $value : null;
    }
}
