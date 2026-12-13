<?php

namespace BitApps\AiKit\Tests\Mcp;

use BitApps\AiKit\Kit;
use BitApps\AiKit\Mcp\Server\JsonRpc;
use BitApps\AiKit\Mcp\Server\McpCallScope;
use BitApps\AiKit\Mcp\Server\McpHostCodecInterface;
use BitApps\AiKit\Mcp\Server\McpHostInterface;
use BitApps\AiKit\Mcp\Server\McpHostReply;
use BitApps\AiKit\Mcp\Server\McpInitRecord;
use BitApps\AiKit\Mcp\Server\McpInitStoreInterface;
use BitApps\AiKit\Mcp\Server\McpServer;
use BitApps\AiKit\Mcp\Server\McpServerOptions;
use BitApps\AiKit\Mcp\Server\RevisionSelector;
use BitApps\AiKit\Mcp\Transport\HttpTransport;
use BitApps\AiKit\Tests\TestCase;
use BitApps\AiKit\Tools\ToolContext;

/**
 * The 2025 initialize record kept by a host store (spec §7b, kit S8), as adapter 0.7.1 keeps session params.
 *
 * @internal
 */
final class McpInitStoreTest extends TestCase
{
    private const LIFECYCLE_REFUSAL = 'Invalid Request: The 2025 lifecycle requires initialization before this request';

    private const META_2026 = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28'];

    private const CLIENT_PARAMS = ['protocolVersion' => '2025-06-18', 'capabilities' => ['roots' => []], 'clientInfo' => ['name' => 'c', 'version' => '1']];

    private const STDIO = [McpServer::METADATA_TRANSPORT => McpServer::TRANSPORT_STDIO];

    private RecordingInitStore $store;

    private ScopeHost $host;

    private ToolContext $call;

    protected function setUp(): void
    {
        parent::setUp();
        \AiKitTestState::$currentUser = 5;
        $this->store = new RecordingInitStore();
        $this->host = new ScopeHost();
        $this->call = new ToolContext(ToolContext::CHANNEL_MCP, 5);
    }

    /** Each successful 2025 `initialize` hands its params to `remember()` once, and the response stays as it was. */
    public function testEachSuccessfulInitializeIsRememberedOnce(): void
    {
        $withStore = $this->server()->handle($this->initialize(), $this->call);
        $withoutStore = $this->serverWith(null)->handle($this->initialize(), $this->call);
        $this->server()->handle($this->initialize(2), $this->call);

        self::assertSame(wp_json_encode($withoutStore), wp_json_encode($withStore));
        self::assertSame([self::CLIENT_PARAMS, self::CLIENT_PARAMS], $this->store->remembered);
        self::assertSame(0, $this->store->recalls);
    }

    /** An error reply from `remember()` replaces the `initialize` response, and the host map gives its status. */
    public function testRememberErrorReplacesTheInitializeResponse(): void
    {
        $this->store->rememberReply = McpHostReply::error(JsonRpc::INTERNAL_ERROR, 'Failed to create session');
        $transport = HttpTransport::forHost($this->context(), $this->server(), static fn (array $response): int => isset($response['error']) ? 500 : 200);

        $response = $transport->handle($this->request($this->initialize()));

        self::assertSame(500, $response->get_status());
        self::assertSame(JsonRpc::error(1, JsonRpc::INTERNAL_ERROR, 'Failed to create session'), $response->get_data());
        self::assertSame([self::CLIENT_PARAMS], $this->store->remembered);
    }

    /** A refused `initialize` is not remembered (W-291: the earlier params stay). */
    public function testRefusedInitializeIsNotRemembered(): void
    {
        $response = $this->server()->handle($this->initialize(1, ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2099']]), $this->call);

        self::assertSame(RevisionSelector::UNSUPPORTED_VERSION, $response['error']['code']);
        self::assertSame([], $this->store->remembered);
    }

    /** An `initialize` refused by the host codec is not remembered (W-291: the earlier params stay). */
    public function testInitializeRefusedByTheCodecIsNotRemembered(): void
    {
        $codec = new RefusingInitializeCodec();

        $response = $this->serverWith($this->store, $codec)->handle($this->initialize(), $this->call);

        self::assertSame(JsonRpc::INVALID_PARAMS, $response['error']['code']);
        self::assertSame(1, $codec->validations);
        self::assertSame([], $this->store->remembered);
    }

    /** An `initialize` the revision does not answer gets method-not-found and is not remembered. */
    public function testInitializeWithoutAMethodEntryIsNotRemembered(): void
    {
        $response = $this->serverWith($this->store, null, ['2026-07-28' => ['tools/list'], '2025-11-25' => ['tools/list'], '2025-06-18' => ['tools/list'], '2024-11-05' => ['tools/list']])->handle($this->initialize(), $this->call);

        self::assertSame(JsonRpc::METHOD_NOT_FOUND, $response['error']['code']);
        self::assertSame([], $this->store->remembered);
    }

    /** A 2026 message shaped like `initialize` is never remembered, even when the host lists the method for 2026. */
    public function testA2026InitializeIsNeverRemembered(): void
    {
        $methods = ['2026-07-28' => ['initialize'], '2025-11-25' => ['initialize'], '2025-06-18' => ['initialize'], '2024-11-05' => ['initialize']];
        $params = self::CLIENT_PARAMS + ['_meta' => self::META_2026 + ['io.modelcontextprotocol/clientCapabilities' => new \stdClass()]];

        $response = $this->serverWith($this->store, null, $methods)->handle($this->message('initialize', $params), $this->call);

        self::assertArrayHasKey('result', $response);
        self::assertSame([], $this->store->remembered);
        self::assertSame(0, $this->store->recalls);
    }

    /** Every 2025 message but `initialize` recalls the record once, notifications included. */
    public function testEach2025NonInitializeMessageRecallsOnce(): void
    {
        $server = $this->server();

        foreach ([$this->message('tools/list'), $this->message('tools/call', ['name' => 'x']), $this->message('ping'), $this->notification()] as $index => $message) {
            $server->handle($message, $this->call);
            self::assertSame($index + 1, $this->store->recalls);
        }
    }

    /** The store is never asked under 2026, nor for a refused revision. */
    public function testNoRecallUnder2026OrForARefusedRevision(): void
    {
        $server = $this->server();

        $server->handle($this->message('tools/list', ['_meta' => self::META_2026 + ['io.modelcontextprotocol/clientCapabilities' => new \stdClass()]]), $this->call);
        $server->handle($this->message('tools/call', ['name' => 'x']), $this->call, null, [McpServer::METADATA_HEADERS => ['mcp-protocol-version' => '2026-07-28']]);
        $server->handle($this->message('tools/list'), $this->call, null, [McpServer::METADATA_HEADERS => ['mcp-protocol-version' => '2099']]);

        self::assertSame(0, $this->store->recalls);
        self::assertSame([], $this->store->remembered);
    }

    /** The recalled params reach the host on `McpCallScope::clientParams()`. */
    public function testRecalledParamsReachTheCallScope(): void
    {
        $this->store->record = new McpInitRecord('3f0c2a9e-0000-4000-8000-000000000001', self::CLIENT_PARAMS);

        $this->server()->handle($this->message('tools/call', ['name' => 'x']), $this->call);

        self::assertSame(self::CLIENT_PARAMS, $this->host->scope->clientParams());
    }

    /** With no record, or under 2026, the scope has empty client params. */
    public function testScopeParamsAreEmptyWithoutARecord(): void
    {
        $server = $this->server();

        $server->handle($this->message('tools/call', ['name' => 'x']), $this->call);
        self::assertSame([], $this->host->scope->clientParams());

        $this->store->record = new McpInitRecord(null, self::CLIENT_PARAMS);
        $this->host->scope = null;
        $recallsBefore = $this->store->recalls;
        $server->handle($this->message('tools/call', ['name' => 'x', '_meta' => self::META_2026 + ['io.modelcontextprotocol/clientCapabilities' => new \stdClass()]]), $this->call);

        self::assertNotNull($this->host->scope);
        self::assertSame([], $this->host->scope->clientParams());
        self::assertSame($recallsBefore, $this->store->recalls);
    }

    /** The record gives its session id and params back unchanged. */
    public function testRecordKeepsItsValues(): void
    {
        $record = new McpInitRecord('s-1', self::CLIENT_PARAMS);

        self::assertSame(['s-1', self::CLIENT_PARAMS], [$record->sessionId(), $record->params()]);
        self::assertNull((new McpInitRecord(null, []))->sessionId());
    }

    /** W-275 end to end: a store that requires `initialize` and has no record refuses a 2025 request before it runs. */
    public function testLifecycleErrorWhenTheStoreRequiresInitialize(): void
    {
        $this->store->requiresInitialize = true;
        $server = $this->server();

        self::assertSame(JsonRpc::error(1, JsonRpc::INVALID_REQUEST, self::LIFECYCLE_REFUSAL), $server->handle($this->message('tools/list'), $this->call, null, self::STDIO));
        self::assertNull($server->handle($this->notification(), $this->call, null, self::STDIO));
        self::assertSame(JsonRpc::error(null, JsonRpc::INVALID_REQUEST, self::LIFECYCLE_REFUSAL), $server->lastRefusedNotification());
        self::assertNull($this->host->scope);

        self::assertArrayHasKey('result', $server->handle($this->initialize(), $this->call, null, self::STDIO));
        self::assertArrayHasKey('result', $server->handle($this->message('tools/list', ['_meta' => self::META_2026 + ['io.modelcontextprotocol/clientCapabilities' => new \stdClass()]]), $this->call, null, self::STDIO));
    }

    /** An unknown revision is refused before the lifecycle rule, with no recall. */
    public function testUnknownRevisionBeatsTheLifecycleRule(): void
    {
        $this->store->requiresInitialize = true;

        $response = $this->server()->handle($this->message('tools/list', ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2099']]), $this->call, null, self::STDIO);

        self::assertSame(RevisionSelector::UNSUPPORTED_VERSION, $response['error']['code']);
        self::assertSame(0, $this->store->recalls);
    }

    /** A record lets the request run even when the store requires `initialize`. */
    public function testARecordSatisfiesTheLifecycle(): void
    {
        $this->store->requiresInitialize = true;
        $this->store->record = new McpInitRecord(null, self::CLIENT_PARAMS);

        $response = $this->server()->handle($this->message('tools/list'), $this->call, null, self::STDIO);

        self::assertSame(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => []]], $response);
    }

    /** Without a store a 2025 request runs before any `initialize`, and the scope has empty client params (kit 2.0.2 behaviour). */
    public function testWithoutAStoreNothingChanges(): void
    {
        $server = $this->serverWith(null);

        self::assertSame(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => []]], $server->handle($this->message('tools/list'), $this->call, null, self::STDIO));
        $server->handle($this->message('tools/call', ['name' => 'x']), $this->call);
        self::assertSame([], $this->host->scope->clientParams());
    }

    /** A store chooses by lifecycle, so it needs the revision selector. */
    public function testAStoreNeedsARevisionSelector(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new McpServerOptions(initStore: $this->store);
    }

    /** An init store needs a host server, like the codec and the selector. */
    public function testAStoreNeedsAHostServer(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new McpServer($this->context(), Kit::boot($this->context())->runner(), new McpServerOptions(revisionSelector: new RevisionSelector(), initStore: $this->store));
    }

    /** A host server with adapter-like options and the test store. */
    private function server(): McpServer
    {
        return $this->serverWith($this->store);
    }

    /** A host server with adapter-like options, the given store, and optionally a codec and method lists. */
    private function serverWith(?McpInitStoreInterface $store, ?McpHostCodecInterface $codec = null, ?array $methods = null): McpServer
    {
        $legacy = ['initialize', 'ping', 'tools/list', 'tools/call'];

        return McpServer::forHost($this->context(), $this->host, new McpServerOptions(
            supported: ['2026-07-28', '2025-11-25', '2025-06-18', '2024-11-05'],
            counterOffer: '2025-11-25',
            batches: McpServerOptions::BATCHES_NEVER,
            methods: $methods ?? ['2026-07-28' => ['tools/list', 'tools/call'], '2025-11-25' => $legacy, '2025-06-18' => $legacy, '2024-11-05' => $legacy],
            codec: $codec,
            revisionSelector: new RevisionSelector(),
            initStore: $store
        ));
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function initialize(int $id = 1, array $extra = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'initialize', 'params' => self::CLIENT_PARAMS + $extra];
    }

    /**
     * @param null|array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function message(string $method, ?array $params = null): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + (null === $params ? [] : ['params' => $params]);
    }

    /** @return array<string, mixed> */
    private function notification(): array
    {
        return ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'];
    }

    /** @param array<string, mixed> $message */
    private function request(array $message): \WP_REST_Request
    {
        $request = new \WP_REST_Request('POST', '/bit-demo/v1/mcp');
        $request->set_body((string) wp_json_encode($message));

        return $request;
    }
}

/**
 * An init store that counts its calls and answers with preset values.
 *
 * @internal
 */
final class RecordingInitStore implements McpInitStoreInterface
{
    /** @var list<array<string, mixed>> */
    public array $remembered = [];

    public int $recalls = 0;

    public ?McpHostReply $rememberReply = null;

    public ?McpInitRecord $record = null;

    public bool $requiresInitialize = false;

    /** Record the params and answer with the preset reply. */
    public function remember(array $params): ?McpHostReply
    {
        $this->remembered[] = $params;

        return $this->rememberReply;
    }

    /** Count the call and answer with the preset record. */
    public function recall(): ?McpInitRecord
    {
        ++$this->recalls;

        return $this->record;
    }

    /** The preset lifecycle rule. */
    public function requiresInitialize(): bool
    {
        return $this->requiresInitialize;
    }
}

/**
 * A host with no tools that remembers the scope of its last call.
 *
 * @internal
 */
final class ScopeHost implements McpHostInterface
{
    public ?McpCallScope $scope = null;

    /** No tools. */
    public function tools(ToolContext $call): array
    {
        return [];
    }

    /** Remember the scope and answer with an empty result. */
    public function call(string $name, array|object $arguments, McpCallScope $scope): McpHostReply
    {
        $this->scope = $scope;

        return McpHostReply::result(['content' => []]);
    }
}

/**
 * A codec that refuses every `initialize` and counts its validations.
 *
 * @internal
 */
final class RefusingInitializeCodec implements McpHostCodecInterface
{
    public int $validations = 0;

    /** Decode the body as plain JSON. */
    public function decode(string $raw): array|McpHostReply
    {
        return json_decode($raw, true);
    }

    /** Count the call and refuse `initialize`. */
    public function validate(string $method, array $params, string $revision): ?McpHostReply
    {
        ++$this->validations;

        return 'initialize' === $method ? McpHostReply::error(JsonRpc::INVALID_PARAMS, 'Invalid params') : null;
    }

    /** Return the result as it is. */
    public function projectResult(string $method, string $revision, array $result): array
    {
        return $result;
    }
}
