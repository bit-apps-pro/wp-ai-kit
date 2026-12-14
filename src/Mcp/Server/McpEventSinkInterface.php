<?php

namespace BitApps\AiKit\Mcp\Server;

/**
 * Receives the server's events, for a host plugin's own logging or hooks.
 *
 * Set through `McpServerOptions` `eventSink`. The server records one `mcp.request`
 * event for each routed request: not for a message it refuses before the method
 * runs (bad envelope, revision, headers, codec `validate()`, unknown method,
 * lifecycle) and not for a notification. Argument values are left out and argument
 * names that look sensitive are masked; `failure_reason` holds host text, so a host
 * that logs it redacts it. When the host throws, the server records the event and rethrows the same
 * exception; `HttpTransport::forHost()` then answers -32603 "Internal error: Handler error occurred" with
 * the message's id and no exception text, and a STDIO loop answers as it chooses. A throw from the init store's `recall()` or `remember()`, from the codec's `validate()` or `projectResult()`, or from the codec's `decode()` (empty `method`, null id) now records one event too, though a plain refusal records none.
 *
 * The tags follow the adapter's key order. The kit cannot know the exception class,
 * so it never records `error_type`. A refused projection records the kit's
 * `error_category`: a host forwarder inserts `error_type` before it. When the host
 * throws, the kit records neither `error_type` nor `error_category`: a host forwarder
 * adds both before `status`, in the adapter's order. A sink that also implements
 * `McpHostFailureObserverInterface` gets the exception in `hostFailed()` just before `record()`.
 * The kit does not know a host's tools either, so a host adds its own component tags
 * (for example an ability name).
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
