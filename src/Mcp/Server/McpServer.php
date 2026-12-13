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
 * host plugin lists and runs them and the kit sends its output as given.
 */
final class McpServer
{
    public const LATEST_PROTOCOL = '2025-11-25';

    public const SUPPORTED_PROTOCOLS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    /** Batching existed only up to this revision. */
    public const LAST_BATCHING_PROTOCOL = '2025-03-26';

    /** The outcome of the last tools/call, for transports that map it to HTTP (step-up 403). */
    private ?array $lastToolFailure = null;

    private ?ToolRunner $runner = null;

    private ?McpHostInterface $host = null;

    /** @param McpHostInterface|ToolRunner $runner the kit's runner, or a host (prefer `forHost()`) */
    public function __construct(private PluginContext $context, McpHostInterface|ToolRunner $runner)
    {
        if ($runner instanceof McpHostInterface) {
            $this->host = $runner;
        } else {
            $this->runner = $runner;
        }
    }

    /** A server whose tools are listed and run by the host plugin. */
    public static function forHost(PluginContext $context, McpHostInterface $host): self
    {
        return new self($context, $host);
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
     * @param mixed       $message
     * @param null|string $revision the protocol revision the transport selected; null means the latest
     *
     * @return null|array<string, mixed> the response, or null for notifications
     */
    public function handle($message, ToolContext $call, ?string $revision = null): ?array
    {
        $this->lastToolFailure = null;

        if (!\is_array($message)) {
            return JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Invalid Request');
        }

        $isNotification = !\array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;

        if ('2.0' !== ($message['jsonrpc'] ?? null) || !\is_string($method) || '' === $method) {
            return $isNotification ? null : JsonRpc::error($id, JsonRpc::INVALID_REQUEST, 'Invalid Request');
        }

        if (str_starts_with($method, 'notifications/')) {
            return null;
        }

        $params = \is_array($message['params'] ?? null) ? $message['params'] : [];

        $response = match ($method) {
            'initialize'               => $this->finish($id, $this->initialize($params)),
            'ping'                     => $this->finish($id, new \stdClass()),
            'tools/list'               => $this->finish($id, ['tools' => $this->listTools($call)]),
            'tools/call'               => $this->callTool($id, $params, $call, $revision ?? self::LATEST_PROTOCOL, $isNotification),
            'resources/list'           => $this->finish($id, ['resources' => []]),
            'resources/templates/list' => $this->finish($id, ['resourceTemplates' => []]),
            'prompts/list'             => $this->finish($id, ['prompts' => []]),
            'logging/setLevel'         => $this->finish($id, new \stdClass()),
            default                    => JsonRpc::error($id, JsonRpc::METHOD_NOT_FOUND, "Method not found: {$method}"),
        };

        return $isNotification ? null : $response;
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

        $instructions = trim($this->context->instructions());
        $instructions = ('' !== $instructions ? $instructions . "\n\n" : '') . UntrustedContent::GUIDANCE;

        return [
            'protocolVersion' => self::supports($requested) ? $requested : self::LATEST_PROTOCOL,
            'capabilities'    => [
                'tools'     => ['listChanged' => false],
                'resources' => new \stdClass(),
                'prompts'   => new \stdClass(),
            ],
            'serverInfo'   => $this->serverInfo(),
            'instructions' => $instructions,
        ];
    }

    /**
     * The one path that turns a result into its JSON-RPC response.
     *
     * @param mixed $id
     * @param mixed $result
     *
     * @return array<string, mixed>
     */
    private function finish($id, $result): array
    {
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
    private function callTool($id, array $params, ToolContext $call, string $revision, bool $isNotification): array
    {
        $name = $params['name'] ?? null;
        if (!\is_string($name) || '' === $name) {
            return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, 'tools/call requires a tool name');
        }

        $arguments = $params['arguments'] ?? [];
        if (null !== $arguments && !\is_array($arguments) && !\is_object($arguments)) {
            return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, 'tools/call arguments must be an object');
        }

        if (null !== $this->host) {
            $scope = new McpCallScope($id, $revision, 'tools/call', $call, fn ($scopeId, array $result): array => $this->finish($scopeId, $result), $isNotification);

            return $this->host->call($name, $arguments ?? [], $scope)->toResponse($scope);
        }

        $result = $this->runner->call($name, $arguments ?? [], $call);

        if ('unknown_tool' === $result->errorCode()) {
            return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, "Unknown tool: {$name}");
        }

        if ($result->isError()) {
            $this->lastToolFailure = ['code' => (string) $result->errorCode(), 'scope' => $result->meta('required_scope')];
        }

        return $this->finish($id, $result->toMcp());
    }
}
