<?php

namespace BitApps\AiKit\Mcp\Server;

/**
 * Chooses the protocol revision of each message, with no session, as MCP 2026-07-28 asks.
 *
 * `2026-07-28` in the `_meta` protocol version or the `MCP-Protocol-Version` header
 * selects 2026-07-28. Otherwise the `_meta` value (or else the header) must be
 * 2025-11-25 or a legacy revision, all served on the 2025-11-25 path; any other value
 * is refused with -32022. A message that names no revision is on the 2025-11-25 path
 * (the stateless rule). Pure and stateless: a JSON `{}` at the client capabilities
 * path must reach it as `\stdClass` (see `McpHostCodecInterface::decode()` and
 * `keepEmptyCapabilities()`), so a JSON `[]` there, a list, is refused.
 *
 * Opt in through `McpServerOptions` `revisionSelector`.
 */
final class RevisionSelector
{
    public const REVISION_2026_07_28 = '2026-07-28';

    public const REVISION_2025_11_25 = '2025-11-25';

    public const META_PROTOCOL_VERSION = 'io.modelcontextprotocol/protocolVersion';

    public const META_CLIENT_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';

    /** MCP error code for a protocol revision the server does not serve. */
    public const UNSUPPORTED_VERSION = -32022;

    public const UNSUPPORTED_MESSAGE = 'Unsupported protocol version';

    public const LIFECYCLE_MESSAGE = 'Invalid Request: The 2025 lifecycle requires initialization before this request';

    public const META_MESSAGE = 'Invalid params: 2026 requests require exact protocolVersion and object clientCapabilities metadata.';

    /**
     * @param list<string> $legacy older revisions accepted and served on the 2025-11-25 path
     */
    public function __construct(private array $legacy = ['2025-06-18', '2024-11-05']) {}

    /**
     * The revisions announced as supported (the -32022 `data.supported` list).
     *
     * @return list<string>
     */
    public function supported(): array
    {
        return [self::REVISION_2026_07_28, self::REVISION_2025_11_25];
    }

    /**
     * Every revision this selector accepts.
     *
     * @return list<string>
     */
    public function revisions(): array
    {
        return [...$this->supported(), ...$this->legacy];
    }

    /**
     * The revision of a message, or the error to send instead.
     *
     * @param array<string, mixed> $message            one JSON-RPC message with a string `method`
     * @param null|string          $headerRevision     the `MCP-Protocol-Version` header, null when absent
     * @param bool                 $awaitingInitialize true when a 2025 request needs an `initialize` that has not happened
     *
     * @return McpHostReply|string an error reply only
     */
    public function select(array $message, ?string $headerRevision, bool $awaitingInitialize = false): McpHostReply|string
    {
        $metaRevision = self::meta($message)[self::META_PROTOCOL_VERSION] ?? null;
        $metaRevision = \is_string($metaRevision) ? $metaRevision : null;

        if (self::REVISION_2026_07_28 === $metaRevision || self::REVISION_2026_07_28 === $headerRevision) {
            return self::REVISION_2026_07_28;
        }

        $requested = $metaRevision ?? $headerRevision;
        if (null !== $requested && !$this->isNegotiable($requested)) {
            return McpHostReply::error(self::UNSUPPORTED_VERSION, self::UNSUPPORTED_MESSAGE, ['requested' => $requested, 'supported' => $this->supported()]);
        }

        if ($awaitingInitialize && 'initialize' !== $message['method']) {
            return McpHostReply::error(JsonRpc::INVALID_REQUEST, self::LIFECYCLE_MESSAGE);
        }

        return self::REVISION_2025_11_25;
    }

    /**
     * Null when a 2026-07-28 message carries the exact protocol version and object client capabilities, else the error.
     *
     * @param array<string, mixed> $message
     *
     * @return null|McpHostReply an error reply only
     */
    public function metaRefusal(array $message): ?McpHostReply
    {
        $meta = self::meta($message);
        $capabilities = $meta[self::META_CLIENT_CAPABILITIES] ?? null;

        if (self::REVISION_2026_07_28 === ($meta[self::META_PROTOCOL_VERSION] ?? null) && self::isObject($capabilities)) {
            return null;
        }

        return McpHostReply::error(JsonRpc::INVALID_PARAMS, self::META_MESSAGE);
    }

    /**
     * The messages with each empty JSON object at the client capabilities path kept as `\stdClass`, for a decoder that makes arrays.
     *
     * @param list<mixed> $messages the framed messages of `$body`, decoded with `json_decode($body, true)`
     *
     * @internal
     *
     * @return list<mixed>
     */
    public static function keepEmptyCapabilities(array $messages, string $body): array
    {
        $tree = null;
        foreach ($messages as $index => $message) {
            if (!\is_array($message) || [] !== (self::meta($message)[self::META_CLIENT_CAPABILITIES] ?? null)) {
                continue;
            }

            $tree ??= json_decode($body);
            $raw = \is_array($tree) ? ($tree[$index] ?? null) : $tree;
            if (($raw->params->_meta->{self::META_CLIENT_CAPABILITIES} ?? null) instanceof \stdClass) {
                $messages[$index]['params']['_meta'][self::META_CLIENT_CAPABILITIES] = new \stdClass();
            }
        }

        return $messages;
    }

    /** Whether a revision is served on the 2025-11-25 path. */
    private function isNegotiable(string $revision): bool
    {
        return self::REVISION_2025_11_25 === $revision || \in_array($revision, $this->legacy, true);
    }

    /**
     * The message's `params._meta`, or an empty array.
     *
     * @param array<string, mixed> $message
     *
     * @return array<string, mixed>
     */
    private static function meta(array $message): array
    {
        $params = $message['params'] ?? null;
        $meta = \is_array($params) ? ($params['_meta'] ?? null) : null;

        return \is_array($meta) ? $meta : [];
    }

    /** Whether a decoded value was a JSON object: a `\stdClass` or a non-empty array that is not a list. */
    private static function isObject(mixed $value): bool
    {
        if ($value instanceof \stdClass) {
            return true;
        }

        return \is_array($value) && [] !== $value && array_keys($value) !== range(0, \count($value) - 1);
    }
}
