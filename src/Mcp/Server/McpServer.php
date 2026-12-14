<?php

namespace BitApps\AiKit\Mcp\Server;

use BitApps\AiKit\PluginContext;
use BitApps\AiKit\Security\UntrustedContent;
use BitApps\AiKit\Tools\ToolContext;
use BitApps\AiKit\Tools\ToolRunner;

/**
 * Transport-independent MCP method dispatch.
 *
 * Supports the stateless subset every Bit plugin needs: initialize, ping,
 * tools/list, tools/call, empty resources/prompts listings (clients probe them)
 * and notifications. Tool failures are results with `isError: true`, as the spec
 * asks; only protocol problems (unknown method, unknown tool, malformed call)
 * are JSON-RPC errors.
 *
 * Built with a `ToolRunner`, the kit owns the tools. Built with `forHost()`, a
 * host plugin lists and runs them and the kit sends its output as given. With a
 * `revisionSelector`, a host may answer `server/discover` and every result is
 * shaped for its revision by `ResultDecorator`.
 */
final class McpServer
{
    public const LATEST_PROTOCOL = '2025-11-25';

    public const SUPPORTED_PROTOCOLS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    /** Batching existed only up to this revision. */
    public const LAST_BATCHING_PROTOCOL = '2025-03-26';

    /** Transport metadata key: the transport's name, `TRANSPORT_HTTP` or `TRANSPORT_STDIO`. */
    public const METADATA_TRANSPORT = 'transport';

    /** Transport metadata key: the request headers that matter to MCP, lower-case names to values. */
    public const METADATA_HEADERS = 'headers';

    public const TRANSPORT_HTTP = 'http';

    public const TRANSPORT_STDIO = 'stdio';

    /** MCP error code for a resource that does not exist, used before 2026-07-28. */
    private const RESOURCE_NOT_FOUND = -32002;

    /** The message of the event recorded when the host throws. */
    private const HANDLER_ERROR = 'Internal error: Handler error occurred';

    /** The outcome of the last tools/call, for transports that map it to HTTP (step-up 403). */
    private ?array $lastToolFailure = null;

    /** The error of the last refused notification, for transports that map it to HTTP. */
    private ?array $lastRefusedNotification = null;

    private ?ToolRunner $runner = null;

    private ?McpHostInterface $host = null;

    /** The init store's record for the message being handled. */
    private ?McpInitRecord $initRecord = null;

    /** The revision the selector chose for the last message, null when it chose none. */
    private ?string $lastRevision = null;

    /** The revision `route()` ran the last message under, null before it chose one. */
    private ?string $routedRevision = null;

    /** The error response of the last result the host codec refused, for the message being handled. */
    private ?array $refusedResponse = null;

    private McpServerOptions $options;

    /** Shapes results per revision; set only with a revision selector. */
    private ?ResultDecorator $decorator = null;

    /**
     * @param McpHostInterface|ToolRunner $runner  the kit's runner, or a host (prefer `forHost()`)
     * @param null|McpServerOptions       $options null is `McpServerOptions::defaults()`
     */
    public function __construct(private PluginContext $context, McpHostInterface|ToolRunner $runner, ?McpServerOptions $options = null)
    {
        $this->options = $options ?? McpServerOptions::defaults();
        if ($runner instanceof McpHostInterface) {
            $this->host = $runner;
        } else {
            $this->runner = $runner;
        }

        if (null === $this->host && null !== $this->options->codec()) {
            throw new \InvalidArgumentException('A host codec needs a host server: use McpServer::forHost().');
        }

        if (null === $this->host && null !== $this->options->revisionSelector()) {
            throw new \InvalidArgumentException('A revision selector needs a host server: use McpServer::forHost().');
        }

        if (null === $this->host && null !== $this->options->initStore()) {
            throw new \InvalidArgumentException('An init store needs a host server: use McpServer::forHost().');
        }

        if (null !== $this->options->revisionSelector()) {
            $this->decorator = $this->resultDecorator();
        }
    }

    /** A server whose tools are listed and run by the host plugin. */
    public static function forHost(PluginContext $context, McpHostInterface $host, ?McpServerOptions $options = null): self
    {
        return new self($context, $host, $options);
    }

    /** What this server announces and accepts. */
    public function options(): McpServerOptions
    {
        return $this->options;
    }

    public static function supports(string $version): bool
    {
        return \in_array($version, self::SUPPORTED_PROTOCOLS, true);
    }

    public static function allowsBatches(?string $version): bool
    {
        return null === $version || '' === $version || version_compare($version, self::LAST_BATCHING_PROTOCOL, '<=');
    }

    /**
     * Handle one decoded JSON-RPC message.
     *
     * With a `revisionSelector` in the options, the server picks the revision from
     * the message and the transport metadata, and `$revision` is not used.
     *
     * In host mode a throw from the host or its init store is answered with -32603 "Internal error: Handler error
     * occurred" (no exception text, the request id kept, nothing for a notification), after the event sink got
     * the throwable through `McpHostFailureObserverInterface`; in kit mode the exception propagates.
     *
     * The 2026-07-28 header checks run only when the metadata names the HTTP transport
     * (`HttpTransport` passes it; the STDIO loop does not).
     *
     * @param mixed                                                      $message
     * @param null|string                                                $revision  the protocol revision the transport selected; null means the latest
     * @param array{transport?: string, headers?: array<string, string>} $transport metadata, keys `METADATA_TRANSPORT` and `METADATA_HEADERS`
     *
     * @return null|array<string, mixed> the response, or null for notifications
     */
    public function handle($message, ToolContext $call, ?string $revision = null, array $transport = []): ?array
    {
        $start = microtime(true);

        try {
            return $this->route($message, $call, $revision, $transport);
        } catch (\Throwable $error) {
            if (null === $this->host || !\is_array($message)) {
                throw $error;
            }

            return $this->answerHostThrow($error, $message, $revision, $transport, $start);
        }
    }

    /**
     * Code and required scope of the last refused tools/call, if any; always null for a host.
     *
     * @return null|array{code: string, scope: ?string}
     */
    public function lastToolFailure(): ?array
    {
        return $this->lastToolFailure;
    }

    /**
     * The error a refused notification would carry (it gets no response), or null.
     *
     * @internal
     *
     * @return null|array<string, mixed>
     */
    public function lastRefusedNotification(): ?array
    {
        return $this->lastRefusedNotification;
    }

    /**
     * The revision the selector chose for the last message, even when a later check refused it; null when it chose none or there is no selector.
     *
     * @internal
     */
    public function lastRevision(): ?string
    {
        return $this->lastRevision;
    }

    /**
     * The internal error for a body the host codec could not decode (null id, no exception text); records one event.
     *
     * @internal
     *
     * @param array{transport?: string, headers?: array<string, string>} $transport
     *
     * @return array<string, mixed>
     */
    public function answerDecodeThrow(\Throwable $error, array $transport, ?string $revision): array
    {
        $response = JsonRpc::error(null, JsonRpc::INTERNAL_ERROR, self::HANDLER_ERROR);
        $sink = $this->options->eventSink();
        if (null !== $sink) {
            $this->recordEvent($sink, '', null, [], $revision ?? self::LATEST_PROTOCOL, $transport, $response, microtime(true), $error);
        }

        return $response;
    }

    /**
     * Route one decoded JSON-RPC message.
     *
     * @param mixed                                                      $message
     * @param array{transport?: string, headers?: array<string, string>} $transport
     *
     * @return null|array<string, mixed>
     */
    private function route($message, ToolContext $call, ?string $revision, array $transport): ?array
    {
        $this->lastToolFailure = null;
        $this->lastRefusedNotification = null;
        $this->initRecord = null;
        $this->lastRevision = null;
        $this->refusedResponse = null;
        $this->routedRevision = null;

        if (!\is_array($message)) {
            return JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Invalid Request');
        }

        $isNotification = !\array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;

        if ('2.0' !== ($message['jsonrpc'] ?? null) || !\is_string($method) || ('' === $method && null === $this->host)) {
            return $isNotification ? null : JsonRpc::error($id, JsonRpc::INVALID_REQUEST, 'Invalid Request');
        }

        $selected = $this->selectRevision($message, $transport);
        if ($selected instanceof McpHostReply) {
            return $this->refuse($selected, $id, $isNotification);
        }

        if (str_starts_with($method, 'notifications/') || ($isNotification && null !== $this->host)) {
            return null;
        }

        $revision = $selected ?? $revision ?? self::LATEST_PROTOCOL;
        $this->routedRevision = $revision;
        $params = \is_array($message['params'] ?? null) ? $message['params'] : [];

        $response = $this->options->answers($method, $revision)
            ? $this->codecRefusal($method, $id, $params, $revision) ?? $this->dispatchObserved($method, $id, $params, $call, $revision, $transport, $isNotification)
            : JsonRpc::error($id, JsonRpc::METHOD_NOT_FOUND, "Method not found: {$method}");

        return $isNotification ? null : $response;
    }

    /**
     * The selected revision, the error to send instead, or null when the options select no revision per message.
     *
     * @param array<string, mixed>                                       $message
     * @param array{transport?: string, headers?: array<string, string>} $transport
     */
    private function selectRevision(array $message, array $transport): McpHostReply|string|null
    {
        $selector = $this->options->revisionSelector();
        if (null === $selector) {
            return null;
        }

        $header = $transport[self::METADATA_HEADERS]['mcp-protocol-version'] ?? null;
        $header = \is_string($header) ? $header : null;
        $selected = $selector->select($message, $header);
        $this->lastRevision = \is_string($selected) ? $selected : null;

        if (RevisionSelector::REVISION_2026_07_28 === $selected) {
            return $this->refusal2026($message, $transport, $selector) ?? $selected;
        }

        return \is_string($selected) && $this->recallAwaitsInitialize($message) ? $selector->select($message, $header, true) : $selected;
    }

    /**
     * The error for a 2026-07-28 message: HTTP header checks first, then the `_meta` check.
     *
     * @param array<string, mixed>                                       $message
     * @param array{transport?: string, headers?: array<string, string>} $transport
     */
    private function refusal2026(array $message, array $transport, RevisionSelector $selector): ?McpHostReply
    {
        $isHttp = self::TRANSPORT_HTTP === ($transport[self::METADATA_TRANSPORT] ?? null);

        return ($isHttp ? HeaderChecks::refusal($message, $transport[self::METADATA_HEADERS] ?? []) : null) ?? $selector->metaRefusal($message);
    }

    /**
     * Recall the init record for a 2025 message other than `initialize`; true when the store requires one and has none.
     *
     * @param array<string, mixed> $message
     */
    private function recallAwaitsInitialize(array $message): bool
    {
        $store = $this->options->initStore();
        if (null === $store || 'initialize' === $message['method']) {
            return false;
        }

        $this->initRecord = $store->recall();

        return null === $this->initRecord && $store->requiresInitialize();
    }

    /**
     * The error response the init store gives for a successful 2025 `initialize`, if any.
     *
     * @param mixed                $id
     * @param array<string, mixed> $params
     *
     * @return null|array<string, mixed>
     */
    private function remember($id, array $params, string $revision): ?array
    {
        $store = $this->options->initStore();
        if (null === $store || RevisionSelector::REVISION_2026_07_28 === $revision) {
            return null;
        }

        return $store->remember($params)?->errorResponse($id);
    }

    /**
     * The error response for a refused request; a refused notification is remembered instead and gets none.
     *
     * @param mixed $id
     *
     * @return null|array<string, mixed>
     */
    private function refuse(McpHostReply $refusal, $id, bool $isNotification): ?array
    {
        $response = $refusal->errorResponse($id);
        if ($isNotification) {
            $this->lastRefusedNotification = $response;

            return null;
        }

        return $response;
    }

    /**
     * The host codec's refusal of this request, if any.
     *
     * @param mixed                $id
     * @param array<string, mixed> $params
     *
     * @return null|array<string, mixed>
     */
    private function codecRefusal(string $method, $id, array $params, string $revision): ?array
    {
        return $this->options->codec()?->validate($method, $params, $revision)?->errorResponse($id);
    }

    /**
     * Run a method and record its `mcp.request` event; a notification and a server with no sink record none. A successful `initialize` is remembered here, so a store that throws gives one error event.
     *
     * @param mixed                                                      $id
     * @param array<string, mixed>                                       $params
     * @param array{transport?: string, headers?: array<string, string>} $transport
     *
     * @return array<string, mixed>
     */
    private function dispatchObserved(string $method, $id, array $params, ToolContext $call, string $revision, array $transport, bool $isNotification): array
    {
        $sink = $this->options->eventSink();
        if (null === $sink || $isNotification) {
            $response = $this->dispatch($method, $id, $params, $call, $revision);

            return $this->remembered($method, $id, $params, $revision, $response) ?? $response;
        }

        $start = microtime(true);

        try {
            $response = $this->dispatch($method, $id, $params, $call, $revision);
            $remembered = $this->remembered($method, $id, $params, $revision, $response);
        } catch (\Throwable $error) {
            if (null === $this->host) {
                $this->recordEvent($sink, $method, $id, $params, $revision, $transport, JsonRpc::error($id, JsonRpc::INTERNAL_ERROR, self::HANDLER_ERROR), $start);
            }

            throw $error;
        }

        $this->recordEvent($sink, $method, $id, $params, $revision, $transport, $response, $start);

        return $remembered ?? $response;
    }

    /**
     * The init store's error response for a successful `initialize`, if any.
     *
     * @param mixed                $id
     * @param array<string, mixed> $params
     * @param array<string, mixed> $response
     *
     * @return null|array<string, mixed>
     */
    private function remembered(string $method, $id, array $params, string $revision, array $response): ?array
    {
        return 'initialize' === $method && !isset($response['error']) ? $this->remember($id, $params, $revision) : null;
    }

    /**
     * The internal error for a host throw: the event goes to the sink first, a notification gets no answer.
     *
     * @param array<string, mixed>                                       $message
     * @param array{transport?: string, headers?: array<string, string>} $transport
     *
     * @return null|array<string, mixed>
     */
    private function answerHostThrow(\Throwable $error, array $message, ?string $revision, array $transport, float $start): ?array
    {
        if (!\array_key_exists('id', $message)) {
            return null;
        }

        $id = $message['id'];
        $response = JsonRpc::error($id, JsonRpc::INTERNAL_ERROR, self::HANDLER_ERROR);
        $sink = $this->options->eventSink();
        if (null !== $sink) {
            $params = \is_array($message['params'] ?? null) ? $message['params'] : [];
            $this->recordEvent($sink, (string) $message['method'], $id, $params, $this->routedRevision ?? $this->lastRevision ?? $revision ?? self::LATEST_PROTOCOL, $transport, $response, $start, $error);
        }

        return $response;
    }

    /**
     * Send one `mcp.request` event to the sink, after the host's throwable if it has one. A `hostFailed()` that throws still gets its event recorded, then propagates; a `record()` that throws never changes the outcome.
     *
     * @param mixed                                                      $id
     * @param array<string, mixed>                                       $params
     * @param array{transport?: string, headers?: array<string, string>} $transport
     * @param array<string, mixed>                                       $response
     */
    private function recordEvent(McpEventSinkInterface $sink, string $method, $id, array $params, string $revision, array $transport, array $response, float $start, ?\Throwable $hostError = null): void
    {
        $transportName = strtoupper($transport[self::METADATA_TRANSPORT] ?? 'unknown');
        $refused = null !== $this->refusedResponse && $response === $this->refusedResponse;
        $tags = RequestEventTags::build($this->context->slug(), $transportName, $method, $id, $params, $this->initRecord?->sessionId(), $revision, $response, $refused);

        try {
            if (null !== $hostError && $sink instanceof McpHostFailureObserverInterface) {
                $sink->hostFailed($hostError);
            }
        } finally {
            try {
                $sink->record(RequestEventTags::EVENT, $tags, (microtime(true) - $start) * 1000);
            } catch (\Throwable) {
                // Telemetry must never replace the response.
            }
        }
    }

    /**
     * Run a method the options allow for this revision.
     *
     * @param mixed                $id
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function dispatch(string $method, $id, array $params, ToolContext $call, string $revision): array
    {
        return match ($method) {
            'initialize'               => $this->finish($id, $method, $revision, $this->initialize($params)),
            'ping', 'logging/setLevel' => $this->finish($id, $method, $revision, new \stdClass()),
            'tools/list'               => $this->finish($id, $method, $revision, ['tools' => $this->listTools($call)]),
            'tools/call'               => $this->callTool($id, $params, $call, $revision),
            'resources/list'           => $this->finish($id, $method, $revision, ['resources' => []]),
            'resources/templates/list' => $this->finish($id, $method, $revision, ['resourceTemplates' => []]),
            'resources/read'           => $this->resourceNotFound($id, $params, $revision),
            'prompts/list'             => $this->finish($id, $method, $revision, ['prompts' => []]),
            'prompts/get'              => $this->promptNotFound($id, $params),
            'server/discover'          => $this->finish($id, $method, $revision, $this->discover()),
            default                    => JsonRpc::error($id, JsonRpc::METHOD_NOT_FOUND, "Method not found: {$method}"),
        };
    }

    /**
     * The kit holds no resources: every read is not found (code -32002 before 2026-07-28, then -32602).
     *
     * @param mixed                $id
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function resourceNotFound($id, array $params, string $revision): array
    {
        $uri = $params['uri'] ?? null;
        if (!\is_string($uri) || '' === $uri) {
            return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, 'resources/read requires a uri');
        }

        $code = '2026-07-28' === $revision ? JsonRpc::INVALID_PARAMS : self::RESOURCE_NOT_FOUND;

        return JsonRpc::error($id, $code, "Resource not found: {$uri}", ['uri' => $uri]);
    }

    /**
     * The kit holds no prompts: every get is not found.
     *
     * @param mixed                $id
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function promptNotFound($id, array $params): array
    {
        $name = $params['name'] ?? null;
        if (!\is_string($name) || '' === $name) {
            return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, 'prompts/get requires a name');
        }

        return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, "Prompt not found: {$name}");
    }

    /**
     * Who this server is. `description`, `websiteUrl` and `icons` are new in
     * 2025-11-25; they are sent on every revision, as older clients ignore keys
     * they do not know.
     *
     * @return array<string, mixed>
     */
    private function serverInfo(): array
    {
        return array_filter([
            'name'        => $this->context->slug(),
            'title'       => $this->context->name(),
            'version'     => $this->context->version(),
            'description' => trim($this->context->description()),
            'websiteUrl'  => $this->context->websiteUrl(),
            'icons'       => $this->context->icons(),
        ], static fn ($value) => '' !== $value && [] !== $value);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = \is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '';

        return [
            'protocolVersion' => $this->options->negotiate($requested),
            'capabilities'    => $this->options->capabilities() ?? [
                'tools'     => ['listChanged' => false],
                'resources' => new \stdClass(),
                'prompts'   => new \stdClass(),
            ],
            'serverInfo'   => $this->options->serverInfo() ?? $this->serverInfo(),
            'instructions' => $this->options->instructions() ?? $this->instructions(),
        ];
    }

    /**
     * The `server/discover` result: the selector's revisions, the discover capabilities and the instructions.
     *
     * @return array<string, mixed>
     */
    private function discover(): array
    {
        $selector = $this->options->revisionSelector();
        if (null === $selector) {
            throw new \LogicException('server/discover needs a revision selector.');
        }

        return [
            'supportedVersions' => $selector->supported(),
            'capabilities'      => McpServerOptions::DISCOVER_CAPABILITIES,
            'instructions'      => $this->options->instructions() ?? $this->instructions(),
        ];
    }

    /** The decorator that names this server by its `serverInfo` name and version. */
    private function resultDecorator(): ResultDecorator
    {
        $serverInfo = $this->options->serverInfo() ?? [];
        $name = $serverInfo['name'] ?? $this->context->slug();
        $version = $serverInfo['version'] ?? $this->context->version();

        return new ResultDecorator((string) $name, (string) $version);
    }

    /** The plugin's instructions followed by the untrusted-data guidance. */
    private function instructions(): string
    {
        $instructions = trim($this->context->instructions());

        return ('' !== $instructions ? $instructions . "\n\n" : '') . UntrustedContent::GUIDANCE;
    }

    /**
     * The one path that turns a result into its JSON-RPC response, through the revision's decoration and the host codec's projection if set; a codec may refuse the result with an error.
     *
     * @param mixed                       $id
     * @param array<string, mixed>|object $result
     *
     * @return array<string, mixed>
     */
    private function finish($id, string $method, string $revision, $result): array
    {
        $result = $this->decorator?->decorate($method, $revision, $result) ?? $result;
        $codec = $this->options->codec();
        if (null !== $codec) {
            $projected = $codec->projectResult($method, $revision, (array) $result);
            if ($projected instanceof McpHostReply) {
                $this->refusedResponse = $projected->errorResponse($id);

                return $this->refusedResponse;
            }

            $result = [] === $projected ? new \stdClass() : $projected;
        }

        return JsonRpc::result($id, $result);
    }

    /**
     * The tools/list entries from the runner or the host.
     *
     * @return list<array<string, mixed>>
     */
    private function listTools(ToolContext $call): array
    {
        return $this->host?->tools($call) ?? $this->runner->listTools($call);
    }

    /**
     * Check a tools/call and pass it to the runner or the host.
     *
     * @param mixed                $id
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function callTool($id, array $params, ToolContext $call, string $revision): array
    {
        $name = $params['name'] ?? null;
        if (!\is_string($name) || ('' === $name && null === $this->host)) {
            return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, 'tools/call requires a tool name');
        }

        $arguments = $params['arguments'] ?? [];
        if (null !== $arguments && !\is_array($arguments) && !\is_object($arguments)) {
            return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, 'tools/call arguments must be an object');
        }

        if (null !== $this->host) {
            $scope = new McpCallScope($id, $revision, 'tools/call', $call, fn ($scopeId, array $result): array => $this->finish($scopeId, 'tools/call', $revision, $result), $this->initRecord?->params() ?? [], $params);

            return $this->host->call($name, $arguments ?? [], $scope)->toResponse($scope);
        }

        $result = $this->runner->call($name, $arguments ?? [], $call);

        if ('unknown_tool' === $result->errorCode()) {
            return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, "Unknown tool: {$name}");
        }

        if ($result->isError()) {
            $this->lastToolFailure = ['code' => (string) $result->errorCode(), 'scope' => $result->meta('required_scope')];
        }

        return $this->finish($id, 'tools/call', $revision, $result->toMcp());
    }
}
