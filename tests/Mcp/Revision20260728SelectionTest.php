<?php

namespace BitApps\AiKit\Tests\Mcp;

use BitApps\AiKit\Mcp\Server\JsonRpc;
use BitApps\AiKit\Mcp\Server\McpCallScope;
use BitApps\AiKit\Mcp\Server\McpHostInterface;
use BitApps\AiKit\Mcp\Server\McpHostReply;
use BitApps\AiKit\Mcp\Server\McpServer;
use BitApps\AiKit\Mcp\Server\McpServerOptions;
use BitApps\AiKit\Mcp\Server\RevisionSelector;
use BitApps\AiKit\Mcp\Transport\HttpTransport;
use BitApps\AiKit\Tests\TestCase;
use BitApps\AiKit\Tools\ToolContext;

/**
 * Per-request revision choice for 2026-07-28, as adapter 0.7.1 does it (spike 4k.0b, every `S3-sel` case).
 *
 * @internal
 */
final class Revision20260728SelectionTest extends TestCase
{
    private const META_2026 = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => []];

    private const UNSUPPORTED_DATA_SUPPORTED = ['2026-07-28', '2025-11-25'];

    private const META_REFUSAL = 'Invalid params: 2026 requests require exact protocolVersion and object clientCapabilities metadata.';

    private const LIFECYCLE_REFUSAL = 'Invalid Request: The 2025 lifecycle requires initialization before this request';

    private SelectionHost $host;

    private McpServer $server;

    private HttpTransport $transport;

    /** @var list<array{0: array<string, mixed>, 1: ?string}> */
    private array $statusCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        \AiKitTestState::$currentUser = 5;
        $this->host = new SelectionHost();
        $this->server = McpServer::forHost($this->context(), $this->host, new McpServerOptions(...self::adapterOptions()));
        $this->transport = HttpTransport::forHost($this->context(), $this->server, function (array $response, ?string $revision): int {
            $this->statusCalls[] = [$response, $revision];

            return self::adapterStatus($response, $revision);
        });
    }

    /** W-006: a 2026-07-28 proposal in `initialize` params is not negotiable and gets the counter-offer. */
    public function testInitializeProposing2026GetsTheCounterOffer(): void
    {
        $response = $this->post($this->initialize('2026-07-28'));

        self::assertSame(200, $response->get_status());
        self::assertSame('2025-11-25', $response->get_data()['result']['protocolVersion']);
    }

    /** W-007, W-008: the header picks the 2025 path, the params pick the answer. */
    public function testInitializeHeaderPicksThePathAndParamsPickTheAnswer(): void
    {
        self::assertSame('2025-11-25', $this->post($this->initialize('2025-11-25'), ['mcp-protocol-version' => '2025-11-25'])->get_data()['result']['protocolVersion']);
        self::assertSame('2025-11-25', $this->post($this->initialize('2025-11-25'), ['mcp-protocol-version' => '2025-06-18'])->get_data()['result']['protocolVersion']);
        self::assertSame('2025-06-18', $this->post($this->initialize('2025-06-18'), ['mcp-protocol-version' => '2025-11-25'])->get_data()['result']['protocolVersion']);
    }

    /** W-009, W-010: an unknown header revision is refused with -32022 and the supported list, even for `initialize`. */
    public function testInitializeWithAnUnknownHeaderIsRefused(): void
    {
        foreach (['2099-01-01', '2025-03-26'] as $requested) {
            $response = $this->post($this->initialize('2025-11-25'), ['mcp-protocol-version' => $requested]);

            self::assertSame(400, $response->get_status());
            self::assertSame($this->unsupported(1, $requested), $response->get_data());
        }
    }

    /** W-011: 2026 metadata selects 2026 before the `initialize` rule, and 2026 has no `initialize`. */
    public function testInitializeUnder2026IsMethodNotFound(): void
    {
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['_meta' => self::META_2026]];

        $response = $this->post($message, ['mcp-protocol-version' => '2026-07-28']);

        self::assertSame(404, $response->get_status());
        self::assertSame(JsonRpc::error(1, JsonRpc::METHOD_NOT_FOUND, 'Method not found: initialize'), $response->get_data());
    }

    /** W-013, W-014: a 2025 `_meta` revision and a stale session header change nothing for `initialize`. */
    public function testInitializeWithA2025MetaRevisionOrAStaleSession(): void
    {
        $expected = json_encode($this->post($this->initialize('2025-11-25'))->get_data());
        $meta = $this->initialize('2025-11-25');
        $meta['params']['_meta'] = ['io.modelcontextprotocol/protocolVersion' => '2025-11-25'];

        self::assertSame($expected, json_encode($this->post($meta)->get_data()));
        self::assertSame($expected, json_encode($this->post($this->initialize('2025-11-25'), ['mcp-session-id' => 'stale'])->get_data()));
    }

    /** W-019 to W-024: stateless rule: a 2025, legacy or missing revision gets the 2025-11-25 path, with no session check. */
    public function testStatelessRuleServesEvery2025RequestOnThe20251125Path(): void
    {
        $expected = $this->post($this->toolsList(), ['mcp-protocol-version' => '2025-11-25']);

        foreach ([[], ['mcp-protocol-version' => '2025-06-18'], ['mcp-protocol-version' => '2024-11-05'], ['mcp-session-id' => 'gone']] as $headers) {
            $response = $this->post($this->toolsList(), $headers);

            self::assertSame(200, $response->get_status());
            self::assertSame($expected->get_data(), $response->get_data());
        }

        $this->post($this->callTool(), ['mcp-protocol-version' => '2024-11-05']);
        self::assertSame('2025-11-25', $this->host->scope->revision());
    }

    /** W-026, W-027: an unknown header revision on a request is refused before anything else. */
    public function testUnknownHeaderRevisionIsRefused(): void
    {
        foreach (['2099-01-01', '2025-03-26'] as $requested) {
            $response = $this->post($this->toolsList(), ['mcp-protocol-version' => $requested]);

            self::assertSame(400, $response->get_status());
            self::assertSame($this->unsupported(1, $requested), $response->get_data());
        }
    }

    /** W-028 to W-030: the `_meta` revision beats the header. */
    public function testMetaRevisionBeatsTheHeader(): void
    {
        $ok = $this->post($this->toolsList(), ['mcp-protocol-version' => '2025-11-25'])->get_data();

        self::assertSame($ok, $this->post($this->toolsList(['io.modelcontextprotocol/protocolVersion' => '2025-06-18']))->get_data());
        self::assertSame($ok, $this->post($this->toolsList(['io.modelcontextprotocol/protocolVersion' => '2025-11-25']), ['mcp-protocol-version' => '2099'])->get_data());

        $refused = $this->post($this->toolsList(['io.modelcontextprotocol/protocolVersion' => '2099']), ['mcp-protocol-version' => '2025-11-25']);
        self::assertSame(400, $refused->get_status());
        self::assertSame($this->unsupported(1, '2099'), $refused->get_data());
    }

    /** W-036: a 2026 request runs with no session check, and the host sees 2026-07-28. */
    public function testA2026RequestIgnoresASessionHeader(): void
    {
        $response = $this->post($this->callTool(self::META_2026), ['mcp-protocol-version' => '2026-07-28', 'mcp-session-id' => 'bogus']);

        self::assertSame(200, $response->get_status());
        self::assertSame('2026-07-28', $this->host->scope->revision());
    }

    /** W-037, W-182: a 2026 header without exact 2026 metadata is refused with -32602 (HTTP 400). */
    public function testA2026HeaderWithoutExactMetadataIsRefused(): void
    {
        $missingCapabilities = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28'];
        $listCapabilities = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => ['elicitation']];

        foreach ([null, $missingCapabilities, $listCapabilities, ['io.modelcontextprotocol/clientCapabilities' => []]] as $meta) {
            $response = $this->post($this->toolsList($meta), ['mcp-protocol-version' => '2026-07-28']);

            self::assertSame(400, $response->get_status());
            self::assertSame(JsonRpc::error(1, JsonRpc::INVALID_PARAMS, self::META_REFUSAL), $response->get_data());
        }
    }

    /** An object of client capabilities, empty or not, is accepted under 2026. */
    public function testObjectCapabilitiesAreAcceptedUnder2026(): void
    {
        $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => ['elicitation' => []]];

        self::assertSame(200, $this->post($this->toolsList($meta), ['mcp-protocol-version' => '2026-07-28'])->get_status());
        self::assertSame(200, $this->post($this->toolsList(self::META_2026), ['mcp-protocol-version' => '2026-07-28'])->get_status());
    }

    /** W-189, W-190: a refused notification answers 400 with no body; a valid one stays 202. */
    public function testRefusedNotificationsAnswer400WithNoBody(): void
    {
        $badCapabilities = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => 'x'];
        $refusedMeta = $this->post($this->notification($badCapabilities), ['mcp-protocol-version' => '2026-07-28']);
        $refusedHeader = $this->post($this->notification(), ['mcp-protocol-version' => '2099-01-01']);
        $accepted = $this->post($this->notification(), ['mcp-protocol-version' => '2025-11-25']);

        self::assertSame([400, null], [$refusedMeta->get_status(), $refusedMeta->get_data()]);
        self::assertSame([400, null], [$refusedHeader->get_status(), $refusedHeader->get_data()]);
        self::assertSame([202, null], [$accepted->get_status(), $accepted->get_data()]);
    }

    /** W-192: a refused notification's status is the higher of 400 and the mapped status. */
    public function testRefusedNotificationStatusIsAtLeast400(): void
    {
        foreach ([200 => 400, 404 => 404] as $mapped => $expected) {
            $transport = HttpTransport::forHost($this->context(), $this->server, static fn (): int => $mapped);

            self::assertSame($expected, $transport->handle($this->request((string) json_encode($this->notification()), ['mcp-protocol-version' => '2099-01-01']))->get_status());
        }
    }

    /** The transport's own header refusal gives way to the per-message -32022 when the server selects revisions. */
    public function testSelectionReplacesTheTransportHeaderRefusal(): void
    {
        $response = $this->post($this->toolsList(), ['mcp-protocol-version' => '1999-01-01']);

        self::assertSame($this->unsupported(1, '1999-01-01'), $response->get_data());
        self::assertSame('1999-01-01', $this->statusCalls[0][1]);
    }

    /** STDIO and HTTP share one path: with no headers, `_meta` alone selects 2026. */
    public function testServerSelectsFromTransportMetadata(): void
    {
        $call = ToolContext::forCurrentUser(ToolContext::CHANNEL_MCP);

        $this->server->handle($this->callTool(self::META_2026), $call, null, [McpServer::METADATA_TRANSPORT => McpServer::TRANSPORT_STDIO]);
        self::assertSame('2026-07-28', $this->host->scope->revision());

        $response = $this->server->handle($this->toolsList(), $call, null, [McpServer::METADATA_HEADERS => ['mcp-protocol-version' => '2099']]);
        self::assertSame($this->unsupported(1, '2099'), $response);
    }

    /** W-275: awaiting `initialize`, a 2025 request gets the lifecycle error; `initialize` and 2026 are not affected. */
    public function testLifecycleErrorBeforeInitialize(): void
    {
        $selector = new RevisionSelector();

        $refusal = $selector->select($this->toolsList(), null, true);
        self::assertInstanceOf(McpHostReply::class, $refusal);
        self::assertSame(JsonRpc::error(1, JsonRpc::INVALID_REQUEST, self::LIFECYCLE_REFUSAL), $refusal->errorResponse(1));

        self::assertSame('2025-11-25', $selector->select($this->initialize('2025-11-25'), null, true));
        self::assertSame('2026-07-28', $selector->select($this->toolsList(self::META_2026), null, true));
        self::assertSame('2025-11-25', $selector->select($this->toolsList(), null));
    }

    /** An unknown revision is refused before the lifecycle rule (W-026 on STDIO). */
    public function testUnknownRevisionBeatsTheLifecycleRule(): void
    {
        $refusal = (new RevisionSelector())->select($this->toolsList(['io.modelcontextprotocol/protocolVersion' => '2099']), null, true);

        self::assertInstanceOf(McpHostReply::class, $refusal);
        self::assertSame($this->unsupported(7, '2099'), $refusal->errorResponse(7));
    }

    /** The selector's revisions must be among the options' supported ones. */
    public function testOptionsRefuseASelectorWithUnsupportedRevisions(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new McpServerOptions(revisionSelector: new RevisionSelector());
    }

    /** Without a selector, the server keeps the transport's revision (no change for existing users). */
    public function testWithoutASelectorTheTransportRevisionIsKept(): void
    {
        $server = McpServer::forHost($this->context(), $this->host);

        $server->handle($this->callTool(self::META_2026), ToolContext::forCurrentUser(ToolContext::CHANNEL_MCP), '2025-06-18', [McpServer::METADATA_HEADERS => ['mcp-protocol-version' => '2099']]);

        self::assertSame('2025-06-18', $this->host->scope->revision());
    }

    /**
     * Options that copy adapter 0.7.1 (spike 4k.0b), with per-request revision selection.
     *
     * @return array<string, mixed>
     */
    private static function adapterOptions(): array
    {
        $lists = ['resources/list', 'resources/templates/list', 'prompts/list', 'tools/list', 'tools/call'];
        $legacy = array_merge(['initialize', 'ping'], $lists);

        return [
            'serverInfo'       => ['name' => 'Bit Agent Bridge', 'version' => '0.1.0'],
            'instructions'     => 'Use the tools.',
            'supported'        => ['2026-07-28', '2025-11-25', '2025-06-18', '2024-11-05'],
            'legacyEcho'       => ['2025-11-25', '2025-06-18', '2024-11-05'],
            'counterOffer'     => '2025-11-25',
            'batches'          => McpServerOptions::BATCHES_NEVER,
            'methods'          => ['2026-07-28' => $lists, '2025-11-25' => $legacy, '2025-06-18' => $legacy, '2024-11-05' => $legacy],
            'revisionSelector' => new RevisionSelector(),
        ];
    }

    /**
     * The adapter's JSON-RPC error to HTTP status map (`McpErrorFactory.php:323-351`), for the codes used here.
     *
     * @param array<string, mixed> $response
     */
    private static function adapterStatus(array $response, ?string $revision): int
    {
        return match ($response['error']['code'] ?? null) {
            null                      => 200,
            JsonRpc::METHOD_NOT_FOUND => 404,
            JsonRpc::INVALID_PARAMS   => '2026-07-28' === $revision ? 400 : 200,
            default                   => 400,
        };
    }

    /** @return array<string, mixed> */
    private function unsupported(int $id, string $requested): array
    {
        return JsonRpc::error($id, RevisionSelector::UNSUPPORTED_VERSION, 'Unsupported protocol version', ['requested' => $requested, 'supported' => self::UNSUPPORTED_DATA_SUPPORTED]);
    }

    /** @return array<string, mixed> */
    private function initialize(string $proposed): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => $proposed, 'capabilities' => [], 'clientInfo' => ['name' => 'c', 'version' => '1']]];
    }

    /**
     * @param null|array<string, mixed> $meta
     *
     * @return array<string, mixed>
     */
    private function toolsList(?array $meta = null): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'] + (null === $meta ? [] : ['params' => ['_meta' => $meta]]);
    }

    /**
     * @param null|array<string, mixed> $meta
     *
     * @return array<string, mixed>
     */
    private function callTool(?array $meta = null): array
    {
        return ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'x'] + (null === $meta ? [] : ['_meta' => $meta])];
    }

    /**
     * @param null|array<string, mixed> $meta
     *
     * @return array<string, mixed>
     */
    private function notification(?array $meta = null): array
    {
        return ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'] + (null === $meta ? [] : ['params' => ['_meta' => $meta]]);
    }

    /**
     * @param array<string, mixed>  $message
     * @param array<string, string> $headers
     */
    private function post(array $message, array $headers = []): \WP_REST_Response
    {
        return $this->transport->handle($this->request((string) json_encode($message), $headers));
    }

    /** @param array<string, string> $headers */
    private function request(string $body, array $headers = []): \WP_REST_Request
    {
        $request = new \WP_REST_Request('POST', '/bit-demo/v1/mcp');
        $request->set_body($body);
        foreach ($headers as $key => $value) {
            $request->set_header($key, $value);
        }

        return $request;
    }
}

/**
 * A host that remembers the scope of its last call.
 *
 * @internal
 */
final class SelectionHost implements McpHostInterface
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
