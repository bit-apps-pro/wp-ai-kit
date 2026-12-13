<?php

namespace BitApps\AiKit\Mcp\Server;

/**
 * Shapes each result for its protocol revision, as adapter 0.7.1 does.
 *
 * Under 2026-07-28 a result gets `resultType: "complete"`, the server's name and
 * version under `_meta` `io.modelcontextprotocol/serverInfo`, and discovery, list and
 * read results also get `ttlMs: 0` and `cacheScope: "private"`. On the 2025-11-25 path
 * a JSON-list `structuredContent` is dropped, as the 2025 schema refuses it. Errors
 * never reach it. Pure; the server applies it before a host codec's `projectResult()`,
 * so a `_meta` that is not an object is left as is for the codec to refuse.
 *
 * Used by `McpServer` when the options have a `revisionSelector`.
 *
 * @internal
 */
final class ResultDecorator
{
    public const RESULT_TYPE_COMPLETE = 'complete';

    public const META_SERVER_INFO = 'io.modelcontextprotocol/serverInfo';

    public const CACHE_SCOPE_PRIVATE = 'private';

    /** Methods whose 2026-07-28 results carry cache hints. */
    private const CACHED_METHODS = ['server/discover', 'tools/list', 'prompts/list', 'resources/list', 'resources/templates/list', 'resources/read'];

    public function __construct(private string $serverName, private string $serverVersion) {}

    /**
     * The result as it is sent under this revision.
     *
     * @param array<string, mixed>|object $result
     *
     * @return array<string, mixed>|object
     */
    public function decorate(string $method, string $revision, array|object $result): array|object
    {
        return RevisionSelector::REVISION_2026_07_28 === $revision
            ? $this->decorate2026($method, $result)
            : self::project2025($result);
    }

    /**
     * The result with the 2026-07-28 fields added.
     *
     * @param array<string, mixed>|object $result
     *
     * @return array<string, mixed>|object
     */
    private function decorate2026(string $method, array|object $result): array|object
    {
        if ($result instanceof \stdClass) {
            $result = get_object_vars($result);
        }

        if (!\is_array($result)) {
            return $result;
        }

        $result['resultType'] = self::RESULT_TYPE_COMPLETE;
        if (\in_array($method, self::CACHED_METHODS, true)) {
            $result['ttlMs'] = 0;
            $result['cacheScope'] = self::CACHE_SCOPE_PRIVATE;
        }

        $result['_meta'] = $this->withServerInfo($result['_meta'] ?? []);

        return $result;
    }

    /**
     * The `_meta` object with the server's info added; anything that is not an object is returned unchanged.
     */
    private function withServerInfo(mixed $meta): mixed
    {
        $serverInfo = ['name' => $this->serverName, 'version' => $this->serverVersion];

        if ($meta instanceof \stdClass) {
            $meta = clone $meta;
            $meta->{self::META_SERVER_INFO} = $serverInfo;

            return $meta;
        }

        if (!\is_array($meta) || ([] !== $meta && self::isList($meta))) {
            return $meta;
        }

        $meta[self::META_SERVER_INFO] = $serverInfo;

        return $meta;
    }

    /**
     * The result without a JSON-list `structuredContent`.
     *
     * @param array<string, mixed>|object $result
     *
     * @return array<string, mixed>|object
     */
    private static function project2025(array|object $result): array|object
    {
        if (\is_array($result) && \is_array($result['structuredContent'] ?? null) && self::isList($result['structuredContent'])) {
            unset($result['structuredContent']);
        }

        return $result;
    }

    /**
     * Whether an array is a JSON list (an empty array is one); `array_is_list()` needs PHP 8.1.
     *
     * @param array<mixed> $value
     */
    private static function isList(array $value): bool
    {
        return [] === $value || array_keys($value) === range(0, \count($value) - 1);
    }
}
