<?php

namespace BitApps\AiKit\Mcp\Server;

/**
 * Implemented by an `McpEventSinkInterface` that wants the exception a host throws.
 *
 * In host mode the server answers a throw with the adapter's internal error and
 * records the `mcp.request` event. Just before that `record()` call it passes the
 * throwable to `hostFailed()`, so the sink can tag the event (an error type and
 * category) from the real exception. The server never sends the exception text
 * to the client. A method that throws here never changes the response.
 */
interface McpHostFailureObserverInterface
{
    /** The exception the host (or its init store) threw for the request whose event is recorded next. */
    public function hostFailed(\Throwable $error): void;
}
