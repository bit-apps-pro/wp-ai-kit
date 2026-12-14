<?php

namespace BitApps\AiKit\Mcp\Transport;

use BitApps\AiKit\Mcp\Auth\BearerGrant;
use BitApps\AiKit\Mcp\Auth\BearerResolverInterface;
use BitApps\AiKit\Mcp\Auth\WwwAuthenticate;
use BitApps\AiKit\Mcp\Server\JsonRpc;
use BitApps\AiKit\Mcp\Server\McpHostReply;
use BitApps\AiKit\Mcp\Server\McpServer;
use BitApps\AiKit\Mcp\Server\RevisionSelector;
use BitApps\AiKit\PluginContext;
use BitApps\AiKit\Tools\ToolContext;

/**
 * Streamable HTTP for MCP on the plugin's REST namespace: `POST <ns>/mcp`.
 *
 * Stateless (no Mcp-Session-Id), JSON responses only (no SSE), as the spec
 * permits. Registered with native register_rest_route(): MCP needs raw JSON-RPC
 * bodies, and wp-kit's router would wrap them in its envelope.
 *
 * Authentication: WordPress itself has already resolved Application Passwords
 * (HTTP Basic) and cookie + REST nonce before the permission callback runs, so a
 * logged-in user here is authenticated by core and is not scope-limited.
 * Otherwise a `Bearer` token is offered to each resolver (OAuth, API keys).
 * Authorization — may this user use the plugin's AI features, which tools — is
 * the ToolGuard's job on every call.
 */
final class HttpTransport
{
    public const ROUTE = '/mcp';

    public const ORIGIN_FILTER = 'bitapps_ai_allowed_origins';

    /** Request headers passed to the server as transport metadata. */
    private const METADATA_HEADERS = ['mcp-protocol-version', 'mcp-method', 'mcp-name'];

    /** The lowest status of a refused notification. */
    private const REFUSED_NOTIFICATION_STATUS = 400;

    /** @var BearerResolverInterface[] */
    private array $resolvers;

    private ?BearerGrant $grant = null;

    private ?string $failure = null;

    /** @var callable(): bool */
    private $personalDataAllowed;

    /** @var null|\Closure(array<string, mixed>, ?string): int set in host mode only */
    private ?\Closure $statusFor = null;

    /**
     * @param BearerResolverInterface[] $resolvers
     * @param null|callable(): ?string  $resourceMetadataUrl RFC 9728 document URL when OAuth is on
     * @param null|callable(): bool     $personalDataAllowed site setting for non-scoped sessions
     */
    public function __construct(
        private PluginContext $context,
        private McpServer $server,
        array $resolvers = [],
        private $resourceMetadataUrl = null,
        ?callable $personalDataAllowed = null
    ) {
        $this->resolvers = array_values(array_filter($resolvers, static fn ($r) => $r instanceof BearerResolverInterface));
        $this->personalDataAllowed = $personalDataAllowed ?? static fn () => false;
    }

    /**
     * A transport for a host plugin that owns authentication, headers and routing.
     *
     * It builds the caller from the user WordPress already resolved, checks no
     * Origin or content type, sets no header and takes every status from
     * `$statusFor(jsonRpcResponse, revision)`; a batch gets its highest status.
     * The revision is the one the server's revision selector chose for the message
     * (null when the server selected none), else the `MCP-Protocol-Version` header.
     * Notifications answer 202 with no body; a refused one answers with no body and
     * at least 400. The route is the host's to register.
     * When the server options carry a host codec, its `decode()` reads the body.
     *
     * @param callable(array<string, mixed>, ?string): int $statusFor
     */
    public static function forHost(PluginContext $context, McpServer $server, callable $statusFor): self
    {
        $transport = new self($context, $server);
        $transport->statusFor = \Closure::fromCallable($statusFor);

        return $transport;
    }

    /** Called on rest_api_init. */
    public function registerRoutes(): void
    {
        if (null !== $this->statusFor) {
            throw new \LogicException('A host-mode transport has no kit route: the host registers its own.');
        }

        self::registerLazily($this->context->restNamespace(), fn (): self => $this);
    }

    /**
     * Register the endpoint without building the server: `$transport` is only
     * called when a request reaches this route, so other REST requests never
     * load the tool registry and the plugin's tools.
     *
     * @param \Closure(): self $transport
     */
    public static function registerLazily(string $namespace, \Closure $transport): void
    {
        register_rest_route($namespace, self::ROUTE, [
            [
                'methods'             => 'POST',
                'callback'            => static fn ($request) => $transport()->handle($request),
                'permission_callback' => static fn ($request) => $transport()->authorize($request),
            ],
            [
                // Streamable HTTP: GET (SSE stream) and DELETE (session end) are optional; this server offers neither.
                'methods'             => 'GET, DELETE, PUT, PATCH',
                'callback'            => static fn () => $transport()->methodNotAllowed(),
                'permission_callback' => '__return_true',
            ],
        ]);
    }

    /**
     * REST permission callback: authenticate, check Origin, check the plugin's
     * "may use AI" rule. Returns true or a WP_Error carrying the status.
     *
     * @param \WP_REST_Request $request
     *
     * @return bool|\WP_Error
     */
    public function authorize($request)
    {
        $this->grant = null;
        $this->failure = null;

        if (!$this->originAllowed((string) $request->get_header('origin'))) {
            $this->failure = 'origin';

            return new \WP_Error('mcp_origin_forbidden', 'This Origin may not call the MCP endpoint.', ['status' => 403]);
        }

        // Types an HTML form can send without a CORS preflight: never valid MCP, refused before any auth.
        $type = strtolower(trim(explode(';', (string) $request->get_header('content_type'))[0]));
        if (\in_array($type, ['application/x-www-form-urlencoded', 'multipart/form-data', 'text/plain'], true)) {
            $this->failure = 'content_type';

            return new \WP_Error('mcp_unsupported_media_type', 'The MCP endpoint accepts application/json only.', ['status' => 415]);
        }

        $userId = \function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

        if ($userId <= 0) {
            $token = self::bearerToken((string) $request->get_header('authorization'));
            if ('' !== $token) {
                foreach ($this->resolvers as $resolver) {
                    $grant = $resolver->resolve($token);
                    if (null !== $grant) {
                        $this->grant = $grant;

                        break;
                    }
                }
            }

            if (null === $this->grant || $this->grant->userId() <= 0 || !self::userExists($this->grant->userId())) {
                $this->grant = null;
                $this->failure = '' === $token ? 'missing' : 'invalid';

                return new \WP_Error('mcp_unauthorized', '' === $token ? 'Authentication required.' : 'The access token is invalid, expired or revoked.', ['status' => 401]);
            }

            wp_set_current_user($this->grant->userId());
            $userId = $this->grant->userId();
        }

        if (!$this->context->canUse($userId)) {
            $this->failure = 'forbidden';

            return new \WP_Error('mcp_forbidden', 'This account may not use AI tools on this site.', ['status' => 403]);
        }

        return true;
    }

    /**
     * @param \WP_REST_Request $request
     *
     * @return \WP_REST_Response
     */
    public function handle($request)
    {
        $options = $this->server->options();
        $version = (string) $request->get_header('mcp-protocol-version');
        if ('' !== $version && !$options->supports($version) && null === $options->revisionSelector()) {
            return $this->refusal(JsonRpc::error(null, JsonRpc::INVALID_REQUEST, "Unsupported MCP-Protocol-Version: {$version}"), $version);
        }

        $revision = '' === $version ? null : $version;
        $decoded = $this->decode((string) $request->get_body(), $revision, self::metadata($request));
        if (!$decoded['ok']) {
            return $this->refusal($decoded['error'], $revision);
        }

        if ($decoded['batch'] && !$options->allowsBatches($version)) {
            return $this->refusal(JsonRpc::error(null, JsonRpc::INVALID_REQUEST, $options->batchRefusedMessage()), $revision);
        }

        return null === $this->statusFor
            ? $this->respond($request, $decoded)
            : $this->respondAsHost($decoded, $revision, self::metadata($request));
    }

    /** @return \WP_REST_Response */
    public function methodNotAllowed()
    {
        $response = new \WP_REST_Response(['code' => 'mcp_method_not_allowed', 'message' => 'The MCP endpoint accepts POST only.'], 405);
        $response->header('Allow', 'POST');

        return $response;
    }

    /**
     * rest_post_dispatch filter: add the challenge to our own 401s.
     *
     * @param mixed $result
     * @param mixed $server
     * @param mixed $request
     *
     * @return mixed
     */
    public function addChallenge($result, $server = null, $request = null)
    {
        if (!$result instanceof \WP_REST_Response || 401 !== $result->get_status() || !$request instanceof \WP_REST_Request) {
            return $result;
        }

        if ($request->get_route() !== '/' . $this->context->restNamespace() . self::ROUTE) {
            return $result;
        }

        $url = $this->metadataUrl();
        $result->header('WWW-Authenticate', null !== $url
            ? WwwAuthenticate::bearer($url, null, 'invalid' === $this->failure ? 'invalid_token' : null)
            : WwwAuthenticate::basic($this->context->name() . ' MCP'));

        return $result;
    }

    /** The full endpoint URL clients connect to. */
    public function endpointUrl(): string
    {
        return rest_url($this->context->restNamespace() . self::ROUTE);
    }

    /**
     * The body as messages: through the host codec in host mode when the server has one, else the kit decoder.
     *
     * @param array{transport: string, headers: array<string, string>} $transport
     *
     * @return array{ok: bool, batch: bool, messages: array<int, mixed>, error: ?array<string, mixed>}
     */
    private function decode(string $body, ?string $revision, array $transport): array
    {
        $codec = null === $this->statusFor ? null : $this->server->options()->codec();
        if (null === $codec) {
            return $this->kitDecode($body);
        }

        try {
            $decoded = $codec->decode($body);
        } catch (\Throwable $error) {
            return ['ok' => false, 'batch' => false, 'messages' => [], 'error' => $this->server->answerDecodeThrow($error, $transport, $revision)];
        }

        if ($decoded instanceof McpHostReply) {
            return ['ok' => false, 'batch' => false, 'messages' => [], 'error' => $decoded->decodeRefusalResponse()];
        }

        if ([] === $decoded) {
            return ['ok' => false, 'batch' => false, 'messages' => [], 'error' => JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Invalid Request')];
        }

        return JsonRpc::frame($decoded, str_starts_with(ltrim($body), '['));
    }

    /**
     * The kit decoder's result; with a revision selector, empty object capabilities stay `\stdClass` as the codec contract asks.
     *
     * @return array{ok: bool, batch: bool, messages: array<int, mixed>, error: ?array<string, mixed>}
     */
    private function kitDecode(string $body): array
    {
        $decoded = JsonRpc::decode($body);
        if (!$decoded['ok'] || null === $this->server->options()->revisionSelector()) {
            return $decoded;
        }

        return ['messages' => RevisionSelector::keepEmptyCapabilities($decoded['messages'], $body)] + $decoded;
    }

    /**
     * What the server may read about this request besides its body.
     *
     * @param \WP_REST_Request $request
     *
     * @return array{transport: string, headers: array<string, string>}
     */
    private static function metadata($request): array
    {
        $headers = [];
        foreach (self::METADATA_HEADERS as $name) {
            $value = $request->get_header($name);
            if (null !== $value) {
                $headers[$name] = (string) $value;
            }
        }

        return [McpServer::METADATA_TRANSPORT => McpServer::TRANSPORT_HTTP, McpServer::METADATA_HEADERS => $headers];
    }

    /** @param \WP_REST_Request $request */
    private function toolContext($request): ToolContext
    {
        if (null !== $this->grant) {
            return new ToolContext(
                ToolContext::CHANNEL_MCP,
                $this->grant->userId(),
                $this->grant->scopes(),
                $this->grant->clientRef(),
                null,
                $this->grant->isUnattended(),
                $this->grant->personalDataAllowed()
            );
        }

        // The User-Agent is whatever the caller sends: shown as a hint, labelled as such.
        $client = trim((string) $request->get_header('user_agent'));

        return new ToolContext(
            ToolContext::CHANNEL_MCP,
            (int) get_current_user_id(),
            null,
            'Application password' . ('' !== $client ? ' · ' . mb_substr($client, 0, 100) : ''),
            null,
            false,
            (bool) ($this->personalDataAllowed)()
        );
    }

    /**
     * The kit's own answer: Bearer step-up, `Cache-Control` and status 200.
     *
     * @param \WP_REST_Request                          $request
     * @param array{batch: bool, messages: list<mixed>} $decoded
     */
    private function respond($request, array $decoded): \WP_REST_Response
    {
        $call = $this->toolContext($request);
        $metadata = self::metadata($request);
        $responses = [];
        $stepUp = null;

        foreach ($decoded['messages'] as $message) {
            $response = $this->server->handle($message, $call, null, $metadata);
            if (null !== $response) {
                $responses[] = $response;
            }

            $failure = $this->server->lastToolFailure();
            if (!$decoded['batch'] && null !== $failure && 'insufficient_scope' === $failure['code'] && null !== $this->grant) {
                $stepUp = $failure['scope'];
            }
        }

        if ([] === $responses) {
            return new \WP_REST_Response(null, 202);
        }

        $rest = new \WP_REST_Response($decoded['batch'] ? $responses : $responses[0], 200);
        // Core decides its no-cache headers before a bearer token signs the user in.
        $rest->header('Cache-Control', 'no-store');

        if (null !== $stepUp) {
            $rest->set_status(403);
            $rest->header('WWW-Authenticate', WwwAuthenticate::bearer($this->metadataUrl(), $stepUp, 'insufficient_scope', 'This connection needs the "' . $stepUp . '" scope.'));
        }

        return $rest;
    }

    /**
     * The host's answer: body and status only, no header.
     *
     * @param array{batch: bool, messages: list<mixed>}                $decoded
     * @param array{transport: string, headers: array<string, string>} $metadata
     */
    private function respondAsHost(array $decoded, ?string $revision, array $metadata): \WP_REST_Response
    {
        $call = ToolContext::forCurrentUser(ToolContext::CHANNEL_MCP);
        $responses = [];
        $statuses = [];

        foreach ($decoded['messages'] as $message) {
            $response = $this->handleOrAnswerThrow($message, $call, $revision, $metadata);
            $selected = $this->selectedRevision($revision);
            if (null !== $response) {
                $responses[] = $response;
                $statuses[] = $this->statusOf($response, $selected);
            }

            $refused = $this->server->lastRefusedNotification();
            if (null !== $refused) {
                $statuses[] = max(self::REFUSED_NOTIFICATION_STATUS, $this->statusOf($refused, $selected));
            }
        }

        if ([] === $statuses) {
            return new \WP_REST_Response(null, 202);
        }

        $body = [] === $responses ? null : ($decoded['batch'] ? $responses : $responses[0]);

        return new \WP_REST_Response($body, max($statuses));
    }

    /**
     * The server's answer, or for a throw from the host the adapter's internal error with this message's id (nothing for a notification); the server has recorded the event.
     *
     * @param mixed                                                    $message
     * @param array{transport: string, headers: array<string, string>} $metadata
     *
     * @return null|array<string, mixed>
     */
    private function handleOrAnswerThrow($message, ToolContext $call, ?string $revision, array $metadata): ?array
    {
        try {
            return $this->server->handle($message, $call, $revision, $metadata);
        } catch (\Throwable) {
            return \is_array($message) && !\array_key_exists('id', $message) ? null : JsonRpc::error($message['id'] ?? null, JsonRpc::INTERNAL_ERROR, McpServer::HANDLER_ERROR);
        }
    }

    /**
     * A pre-dispatch refusal: 400 in kit mode, the host's status in host mode.
     *
     * @param array<string, mixed> $error
     */
    private function refusal(array $error, ?string $revision): \WP_REST_Response
    {
        return new \WP_REST_Response($error, null === $this->statusFor ? 400 : $this->statusOf($error, $revision));
    }

    /** The revision the server selected for the last message, or the header revision when it selects none. */
    private function selectedRevision(?string $headerRevision): ?string
    {
        return null === $this->server->options()->revisionSelector() ? $headerRevision : $this->server->lastRevision();
    }

    /** @param array<string, mixed> $response */
    private function statusOf(array $response, ?string $revision): int
    {
        return ($this->statusFor)($response, $revision);
    }

    private function metadataUrl(): ?string
    {
        if (null === $this->resourceMetadataUrl) {
            return null;
        }

        $url = ($this->resourceMetadataUrl)();

        return \is_string($url) && '' !== $url ? $url : null;
    }

    /**
     * Browsers send Origin; server-to-server clients (claude.ai, ChatGPT, CLIs)
     * usually do not. A present Origin must be this site or explicitly allowed
     * (DNS-rebinding protection the MCP transport spec asks for).
     */
    private function originAllowed(string $origin): bool
    {
        if ('' === $origin) {
            return true;
        }

        // `null` comes from sandboxed frames and file: pages: never this site.
        if ('null' === $origin) {
            return false;
        }

        if (self::originOf($origin) === self::originOf(home_url())) {
            return true;
        }

        $allowed = apply_filters(self::ORIGIN_FILTER, [], $this->context->slug());

        return \is_array($allowed) && \in_array(rtrim($origin, '/'), array_map(static fn ($o) => rtrim((string) $o, '/'), $allowed), true);
    }

    /** scheme://host:port, lower-cased, default ports filled in. */
    private static function originOf(string $url): string
    {
        $parts = parse_url($url);
        if (!\is_array($parts) || empty($parts['host'])) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $port = (int) ($parts['port'] ?? ('http' === $scheme ? 80 : 443));

        return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
    }

    private static function bearerToken(string $header): string
    {
        return preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m) ? $m[1] : '';
    }

    private static function userExists(int $userId): bool
    {
        return !\function_exists('get_userdata') || false !== get_userdata($userId);
    }
}
