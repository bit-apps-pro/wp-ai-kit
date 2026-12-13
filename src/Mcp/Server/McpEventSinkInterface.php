<?php

namespace BitApps\AiKit\Mcp\Server;

/**
 * Receives the server's events, for a host plugin's own logging or hooks.
 *
 * Set through `McpServerOptions` `eventSink`. The server records one `mcp.request`
 * event for each routed request: not for a message it refuses before the method
 * runs (bad envelope, revision, headers, codec `validate()`, unknown method,
 * lifecycle) and not for a notification. The tags carry no argument values and no
 * secrets: argument names that look sensitive are masked. The kit does not know
 * a host's tools, so a host adds its own component tags (for example an ability name).
 * A sink that throws never changes the response: the server drops the exception.
 */
interface McpEventSinkInterface
{
    /**
     * One event.
     *
     * @param array<string, mixed> $tags       the event's tags, in a fixed key order
     * @param null|float           $durationMs time spent in the method, in milliseconds
     */
    public function record(string $event, array $tags, ?float $durationMs): void;
}
