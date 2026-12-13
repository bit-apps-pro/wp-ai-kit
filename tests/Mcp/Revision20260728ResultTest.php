<?php

namespace BitApps\AiKit\Tests\Mcp;

use BitApps\AiKit\Mcp\Server\JsonRpc;
use BitApps\AiKit\Mcp\Server\McpCallScope;
use BitApps\AiKit\Mcp\Server\McpHostCodecInterface;
use BitApps\AiKit\Mcp\Server\McpHostInterface;
use BitApps\AiKit\Mcp\Server\McpHostReply;
use BitApps\AiKit\Mcp\Server\McpServer;
use BitApps\AiKit\Mcp\Server\McpServerOptions;
use BitApps\AiKit\Mcp\Server\ResultDecorator;
use BitApps\AiKit\Mcp\Server\RevisionSelector;
use BitApps\AiKit\Mcp\Transport\HttpTransport;
use BitApps\AiKit\Tests\TestCase;
use BitApps\AiKit\Tools\ToolContext;

/**
 * The 2026-07-28 result side and `server/discover`, as adapter 0.7.1 does them (spike 4k.0b, every `S3-res` case).
 *
 * @internal
 */
final class Revision20260728ResultTest extends TestCase
{
    private const SERVER_INFO = ['name' => 'Bit Agent Bridge', 'version' => '0.1.0'];

    private const META_SERVER_INFO = ['io.modelcontextprotocol/serverInfo' => self::SERVER_INFO];

    private const INSTRUCTIONS = 'Use the tools.';

    private const LIST_DEFAULTS = ['resultType' => 'complete', 'ttlMs' => 0, 'cacheScope' => 'private', '_meta' => self::META_SERVER_INFO];

    private ResultHost $host;

    protected function setUp(): void
    {
        parent::setUp();
        \AiKitTestState::$currentUser = 5;
        $this->host = new ResultHost();
    }

    /** W-049, W-289: server/discover answers the selector's revisions, the discover capabilities and the instructions, then the list defaults. */
    public function testServerDiscoverComesFromTheOptions(): void
    {
        $expected = [
            'supportedVersions' => ['2026-07-28', '2025-11-25'],
            'capabilities'      => [
                'prompts'   => ['listChanged' => false],
                'resources' => ['listChanged' => false],
                'tools'     => ['listChanged' => false],
            ],
            'instructions' => self::INSTRUCTIONS,
        ] + self::LIST_DEFAULTS;

        self::assertSame($expected, $this->result2026('server/discover'));
    }

    /** W-045: server/discover is not a 2025 method. */
    public function testServerDiscoverIsNotFoundUnder2025(): void
    {
        $response = $this->server()->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'server/discover'], $this->call());

        self::assertSame(JsonRpc::error(1, JsonRpc::METHOD_NOT_FOUND, 'Method not found: server/discover'), $response);
    }

    /** W-052 to W-054, W-077: list results get resultType, ttlMs, cacheScope and the serverInfo `_meta`, in that order. */
    public function testListResultsGetTheListDefaults(): void
    {
        $this->host->tools = [['name' => 'content-list']];

        self::assertSame(['resources' => []] + self::LIST_DEFAULTS, $this->result2026('resources/list'));
        self::assertSame(['resourceTemplates' => []] + self::LIST_DEFAULTS, $this->result2026('resources/templates/list'));
        self::assertSame(['prompts' => []] + self::LIST_DEFAULTS, $this->result2026('prompts/list'));
        self::assertSame(['tools' => [['name' => 'content-list']]] + self::LIST_DEFAULTS, $this->result2026('tools/list'));
    }

    /** W-078: a tools/call success gets resultType and `_meta`, but no ttlMs or cacheScope. */
    public function testToolCallSuccessGetsResultTypeAndMeta(): void
    {
        $this->host->reply = ['content' => [['type' => 'text', 'text' => '{}']], 'isError' => false, 'structuredContent' => ['ok' => true]];

        $expected = $this->host->reply + ['resultType' => 'complete', '_meta' => self::META_SERVER_INFO];

        self::assertSame($expected, $this->result2026('tools/call', ['name' => 'content-list']));
    }

    /** W-079: a tools/call with `isError` is decorated the same way. */
    public function testToolCallErrorResultIsDecorated(): void
    {
        $this->host->reply = ['content' => [['type' => 'text', 'text' => 'failed']], 'isError' => true];

        $expected = $this->host->reply + ['resultType' => 'complete', '_meta' => self::META_SERVER_INFO];

        self::assertSame($expected, $this->result2026('tools/call', ['name' => 'content-list']));
    }

    /** W-080: a confirmation envelope is a result like any other. */
    public function testConfirmationEnvelopeIsDecorated(): void
    {
        $envelope = ['status' => 'confirmation_required', 'confirm_token' => 'bca_ot_x'];
        $this->host->reply = ['content' => [['type' => 'text', 'text' => 'confirm']], 'isError' => false, 'structuredContent' => $envelope];

        $result = $this->result2026('tools/call', ['name' => 'content-delete']);

        self::assertSame($envelope, $result['structuredContent']);
        self::assertSame(['content', 'isError', 'structuredContent', 'resultType', '_meta'], array_keys($result));
    }

    /** A resultType a host gives is replaced by `complete`, in its own position. */
    public function testResultTypeIsAlwaysComplete(): void
    {
        $this->host->reply = ['resultType' => 'other', 'content' => []];

        self::assertSame(['resultType' => 'complete', 'content' => [], '_meta' => self::META_SERVER_INFO], $this->result2026('tools/call', ['name' => 'content-list']));
    }

    /** W-081: error responses, the kit's and the host's, are never decorated. */
    public function testErrorsAreNotDecorated(): void
    {
        $this->host->error = McpHostReply::error(JsonRpc::INVALID_PARAMS, 'Unknown tool: x');

        self::assertSame(JsonRpc::error(1, JsonRpc::INVALID_PARAMS, 'Resource not found: x://y', ['uri' => 'x://y']), $this->handle2026('resources/read', ['uri' => 'x://y']));
        self::assertSame(JsonRpc::error(1, JsonRpc::INVALID_PARAMS, 'Prompt not found: p'), $this->handle2026('prompts/get', ['name' => 'p']));
        self::assertSame(JsonRpc::error(1, JsonRpc::INVALID_PARAMS, 'Unknown tool: x'), $this->handle2026('tools/call', ['name' => 'x']));
    }

    /** W-082: the host status map gets the selected revision, so -32602 can be 200 under 2025 and 400 under 2026. */
    public function testInvalidParamsStatusFollowsTheRevision(): void
    {
        $transport = HttpTransport::forHost($this->context(), $this->server(), static fn (array $response, ?string $revision): int => isset($response['error']) && '2026-07-28' === $revision ? 400 : 200);
        $headers = ['mcp-protocol-version' => '2026-07-28', 'mcp-method' => 'prompts/get', 'mcp-name' => 'p'];

        $under2026 = $transport->handle($this->request($this->message('prompts/get', ['name' => 'p']), $headers));
        $under2025 = $transport->handle($this->request(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'prompts/get', 'params' => ['name' => 'p']], []));

        self::assertSame([400, JsonRpc::INVALID_PARAMS], [$under2026->get_status(), $under2026->get_data()['error']['code']]);
        self::assertSame([200, JsonRpc::INVALID_PARAMS], [$under2025->get_status(), $under2025->get_data()['error']['code']]);
    }

    /** W-083, W-084: a JSON-list structuredContent, empty or not, is dropped under 2025 and kept under 2026. */
    public function testListStructuredContentIsDroppedOnlyUnder2025(): void
    {
        foreach ([[1, 2], []] as $list) {
            $this->host->reply = ['content' => [], 'structuredContent' => $list];

            self::assertSame(['content' => []], $this->result2025('tools/call', ['name' => 'content-list']));
            self::assertSame($list, $this->result2026('tools/call', ['name' => 'content-list'])['structuredContent']);
        }
    }

    /** The 2025 path keeps an object structuredContent and adds no 2026 field. */
    public function testThe2025PathKeepsObjectsAndAddsNothing(): void
    {
        $this->host->reply = ['content' => [], 'structuredContent' => ['ok' => true]];

        self::assertSame($this->host->reply, $this->result2025('tools/call', ['name' => 'content-list']));
        self::assertSame(['tools' => []], $this->result2025('tools/list'));
    }

    /** W-085: a host `_meta` object keeps its keys, and serverInfo is added after them. */
    public function testHostMetaKeepsItsKeys(): void
    {
        $this->host->reply = ['content' => [], '_meta' => ['vendor/trace' => 'abc']];

        self::assertSame(['vendor/trace' => 'abc'] + self::META_SERVER_INFO, $this->result2026('tools/call', ['name' => 'content-list'])['_meta']);
    }

    /** W-085: a `_meta` that is not an object is left as is, so a host codec sees the invalid shape and refuses it. */
    public function testInvalidMetaIsLeftForTheCodec(): void
    {
        $decorator = new ResultDecorator(self::SERVER_INFO['name'], self::SERVER_INFO['version']);

        self::assertSame(['a', 'b'], $decorator->decorate('tools/call', '2026-07-28', ['_meta' => ['a', 'b']])['_meta']);
        self::assertSame('text', $decorator->decorate('tools/call', '2026-07-28', ['_meta' => 'text'])['_meta']);
    }

    /** An empty `\stdClass` `_meta` is an empty object: serverInfo goes in, and the host's object is not changed. */
    public function testObjectMetaGetsServerInfo(): void
    {
        $meta = new \stdClass();
        $decorated = (new ResultDecorator('n', '1'))->decorate('tools/call', '2026-07-28', ['_meta' => $meta]);

        self::assertEquals((object) ['io.modelcontextprotocol/serverInfo' => ['name' => 'n', 'version' => '1']], $decorated['_meta']);
        self::assertEquals(new \stdClass(), $meta);
    }

    /** An empty object result (the kit's ping) is decorated as an empty object. */
    public function testEmptyObjectResultIsDecorated(): void
    {
        $decorated = (new ResultDecorator('n', '1'))->decorate('ping', '2026-07-28', new \stdClass());

        self::assertSame(['resultType' => 'complete', '_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => 'n', 'version' => '1']]], $decorated);
    }

    /** The host codec projects the decorated result, and what it returns is sent. */
    public function testTheCodecProjectsTheDecoratedResult(): void
    {
        $codec = new DecoratedResultCodec();

        $result = $this->result2026('prompts/list', [], $this->server($codec));

        self::assertSame([['prompts/list', '2026-07-28', ['prompts' => []] + self::LIST_DEFAULTS]], $codec->projected);
        self::assertSame(['projected' => true], $result);
    }

    /** W-267: `scope->complete()` gives the decorated response under 2026. */
    public function testScopeCompletionIsDecorated(): void
    {
        $this->host->reply = ['content' => []];

        $response = $this->handle2026('tools/call', ['name' => 'content-list']);

        self::assertSame($response, $this->host->scope?->complete(['content' => []]));
        self::assertSame('complete', $response['result']['resultType']);
    }

    /** W-288: over STDIO a 2026 request with `_meta` only is decorated. */
    public function testStdioResultsAreDecorated(): void
    {
        self::assertSame(['tools' => []] + self::LIST_DEFAULTS, $this->result2026('tools/list'));
    }

    /** Without a server serverInfo option, `_meta` names the plugin by slug and version. */
    public function testMetaServerInfoFallsBackToThePluginContext(): void
    {
        $result = $this->result2026('prompts/list', [], $this->server(null, null));

        self::assertSame(['io.modelcontextprotocol/serverInfo' => ['name' => 'bit-demo', 'version' => '1.2.3']], $result['_meta']);
    }

    /** A host server without a revision selector decorates nothing. */
    public function testNoSelectorMeansNoDecoration(): void
    {
        $this->host->reply = ['content' => [], 'structuredContent' => [1]];
        $server = McpServer::forHost($this->context(), $this->host);

        $response = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'x']], $this->call(), '2025-11-25');

        self::assertSame(JsonRpc::result(1, ['content' => [], 'structuredContent' => [1]]), $response);
    }

    /** server/discover cannot be switched on without a revision selector. */
    public function testServerDiscoverNeedsASelector(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('server/discover needs a revision selector.');

        new McpServerOptions(supported: ['2025-11-25'], methods: ['2025-11-25' => ['server/discover']]);
    }

    /** W-045: the adapter never answers server/discover on a 2025 revision, so the options refuse it. */
    public function testServerDiscoverIsRefusedForAnyRevisionBut2026(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('server/discover is answered only for revision 2026-07-28.');

        new McpServerOptions(
            supported: ['2026-07-28', '2025-11-25', '2025-06-18', '2024-11-05'],
            methods: ['2026-07-28' => [], '2025-11-25' => ['server/discover'], '2025-06-18' => [], '2024-11-05' => []],
            revisionSelector: new RevisionSelector(),
        );
    }

    /** The kit's default options do not answer server/discover. */
    public function testDefaultOptionsDoNotAnswerServerDiscover(): void
    {
        self::assertFalse(McpServerOptions::defaults()->answers('server/discover', '2025-11-25'));
    }

    /**
     * A host server with options that copy adapter 0.7.1, with the given codec and server info.
     *
     * @param null|array<string, mixed> $serverInfo
     */
    private function server(?McpHostCodecInterface $codec = null, ?array $serverInfo = self::SERVER_INFO): McpServer
    {
        $lists = ['resources/list', 'resources/templates/list', 'prompts/list', 'tools/list', 'tools/call', 'resources/read', 'prompts/get'];
        $legacy = array_merge(['initialize', 'ping'], $lists);

        return McpServer::forHost($this->context(), $this->host, new McpServerOptions(
            serverInfo: $serverInfo,
            instructions: self::INSTRUCTIONS,
            supported: ['2026-07-28', '2025-11-25', '2025-06-18', '2024-11-05'],
            legacyEcho: ['2025-11-25', '2025-06-18', '2024-11-05'],
            counterOffer: '2025-11-25',
            batches: McpServerOptions::BATCHES_NEVER,
            methods: ['2026-07-28' => ['server/discover', ...$lists], '2025-11-25' => $legacy, '2025-06-18' => $legacy, '2024-11-05' => $legacy],
            codec: $codec,
            revisionSelector: new RevisionSelector(),
        ));
    }

    /**
     * The 2026 result of a method over STDIO.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function result2026(string $method, array $params = [], ?McpServer $server = null): array
    {
        $response = $this->handle2026($method, $params, $server);
        self::assertArrayHasKey('result', $response, (string) json_encode($response));

        return $response['result'];
    }

    /**
     * The 2026 response of a method over STDIO.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function handle2026(string $method, array $params = [], ?McpServer $server = null): array
    {
        $transport = [McpServer::METADATA_TRANSPORT => McpServer::TRANSPORT_STDIO];

        return (array) ($server ?? $this->server())->handle($this->message($method, $params), $this->call(), null, $transport);
    }

    /**
     * The 2025-11-25 result of a method with no revision named.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function result2025(string $method, array $params = []): array
    {
        $response = (array) $this->server()->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $this->call());
        self::assertArrayHasKey('result', $response, (string) json_encode($response));

        return (array) $response['result'];
    }

    /**
     * A 2026 request with valid metadata added to the params.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function message(string $method, array $params): array
    {
        $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass()];

        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params + ['_meta' => $meta]];
    }

    /** The caller of every message. */
    private function call(): ToolContext
    {
        return ToolContext::forCurrentUser(ToolContext::CHANNEL_MCP);
    }

    /**
     * An HTTP POST of a message with these headers.
     *
     * @param array<string, mixed>  $message
     * @param array<string, string> $headers
     */
    private function request(array $message, array $headers): \WP_REST_Request
    {
        $request = new \WP_REST_Request('POST', '/bit-demo/v1/mcp');
        $request->set_body((string) json_encode($message));
        foreach ($headers as $key => $value) {
            $request->set_header($key, $value);
        }

        return $request;
    }
}

/**
 * A host with set tools and a set reply, that remembers the scope of its last call.
 *
 * @internal
 */
final class ResultHost implements McpHostInterface
{
    /** @var list<array<string, mixed>> */
    public array $tools = [];

    /** @var array<string, mixed> */
    public array $reply = ['content' => []];

    public ?McpHostReply $error = null;

    public ?McpCallScope $scope = null;

    /** The set tools. */
    public function tools(ToolContext $call): array
    {
        return $this->tools;
    }

    /** Remember the scope and answer with the set error or reply. */
    public function call(string $name, array|object $arguments, McpCallScope $scope): McpHostReply
    {
        $this->scope = $scope;

        return $this->error ?? McpHostReply::result($this->reply);
    }
}

/**
 * A codec that records what it projects and sends a fixed result.
 *
 * @internal
 */
final class DecoratedResultCodec implements McpHostCodecInterface
{
    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    public array $projected = [];

    /** Decode as the kit does. */
    public function decode(string $raw): array|McpHostReply
    {
        return (array) json_decode($raw, true);
    }

    /** Accept every request. */
    public function validate(string $method, array $params, string $revision): ?McpHostReply
    {
        return null;
    }

    /** Record the result and send a fixed one. */
    public function projectResult(string $method, string $revision, array $result): array
    {
        $this->projected[] = [$method, $revision, $result];

        return ['projected' => true];
    }
}
