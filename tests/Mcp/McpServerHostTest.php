<?php

namespace BitApps\AiKit\Tests\Mcp;

use BitApps\AiKit\Contract;
use BitApps\AiKit\Kit;
use BitApps\AiKit\Mcp\Server\JsonRpc;
use BitApps\AiKit\Mcp\Server\McpCallScope;
use BitApps\AiKit\Mcp\Server\McpHostInterface;
use BitApps\AiKit\Mcp\Server\McpHostReply;
use BitApps\AiKit\Mcp\Server\McpServer;
use BitApps\AiKit\Tests\TestCase;
use BitApps\AiKit\Tools\ToolContext;

/**
 * @internal
 */
final class McpServerHostTest extends TestCase
{
    /** tools/list, tools/call and an unknown tool on the runner path, recorded on kit 2.0.2. */
    private const RUNNER_SNAPSHOT = '[{"jsonrpc":"2.0","id":1,"result":{"tools":[{"name":"list_forms","title":"list_forms","description":"Forms.","inputSchema":{"type":"object","properties":{}},"annotations":{"title":"list_forms","readOnlyHint":true,"destructiveHint":false,"idempotentHint":true,"openWorldHint":false}}]}},{"jsonrpc":"2.0","id":2,"result":{"content":[{"type":"text","text":"[\n    {\n        \"id\": 1\n    }\n]"}],"isError":false,"structuredContent":{"items":[{"id":1}]}}},{"jsonrpc":"2.0","id":3,"error":{"code":-32602,"message":"Unknown tool: nope"}}]';

    private RecordingHost $host;

    private McpServer $server;

    private ToolContext $call;

    protected function setUp(): void
    {
        parent::setUp();
        $this->host = new RecordingHost();
        $this->server = McpServer::forHost($this->context(), $this->host);
        $this->call = new ToolContext(ToolContext::CHANNEL_MCP, 3);
    }

    /** Host mode without a codec answers an empty method with Method not found, not Invalid Request. */
    public function testEmptyMethodIsMethodNotFoundWithoutACodec(): void
    {
        $response = $this->server->handle(['jsonrpc' => '2.0', 'id' => 4, 'method' => ''], $this->call);

        self::assertSame(['jsonrpc' => '2.0', 'id' => 4, 'error' => ['code' => -32601, 'message' => 'Method not found: ']], $response);
    }

    /** The host's tool arrays reach the wire byte for byte. */
    public function testToolsListSendsTheHostArraysAsGiven(): void
    {
        $this->host->tools = [
            [
                'name'        => 'content-read',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
                'annotations' => ['readOnlyHint' => true, 'x-extra' => 'kept'],
                '_meta'       => ['bit/scope' => 'read'],
            ],
            [
                'name'         => 'content-update',
                'inputSchema'  => ['oneOf' => [['type' => 'object'], ['type' => 'array', 'items' => []]]],
                'outputSchema' => ['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']]],
            ],
        ];

        $response = $this->send(['id' => 7, 'method' => 'tools/list']);

        self::assertSame(
            wp_json_encode(['jsonrpc' => '2.0', 'id' => 7, 'result' => ['tools' => $this->host->tools]]),
            wp_json_encode($response)
        );
        self::assertSame($this->call, $this->host->listedFor);
    }

    /** A host result comes out unchanged and no failure is recorded. */
    public function testToolsCallSendsTheHostResultAsGiven(): void
    {
        $result = ['content' => [['type' => 'text', 'text' => '{}']], 'structuredContent' => new \stdClass(), 'isError' => true, '_meta' => ['k' => []]];
        $this->host->reply = McpHostReply::result($result);

        $response = $this->send(['id' => 'a', 'method' => 'tools/call', 'params' => ['name' => 'content-read', 'arguments' => ['id' => 5]]]);

        self::assertSame(wp_json_encode(['jsonrpc' => '2.0', 'id' => 'a', 'result' => $result]), wp_json_encode($response));
        self::assertSame(['content-read', ['id' => 5]], [$this->host->calledName, $this->host->calledArguments]);
        self::assertNull($this->server->lastToolFailure());
    }

    /** A host error is the JSON-RPC error the host gave. */
    public function testToolsCallSendsTheHostErrorAsGiven(): void
    {
        $this->host->reply = McpHostReply::error(-32602, 'Tool not found', ['tool' => 'nope']);

        $response = $this->send(['id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'nope']]);

        self::assertSame(['jsonrpc' => '2.0', 'id' => 4, 'error' => ['code' => -32602, 'message' => 'Tool not found', 'data' => ['tool' => 'nope']]], $response);
        self::assertSame([], $this->host->calledArguments, 'missing arguments arrive as an empty array');
    }

    /** A host error without data has no data key. */
    public function testHostErrorWithoutDataOmitsTheKey(): void
    {
        $this->host->reply = McpHostReply::error(-32603, 'Internal error');

        self::assertSame(['code' => -32603, 'message' => 'Internal error'], $this->send(['id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'x']])['error']);
    }

    /** The scope carries the request id, the selected revision, the method and the caller. */
    public function testScopeCarriesTheRequestFacts(): void
    {
        $this->server->handle(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => 'x']], $this->call, '2025-06-18');
        $scope = $this->host->scope;

        self::assertSame([9, '2025-06-18', 'tools/call'], [$scope->id(), $scope->revision(), $scope->method()]);
        self::assertSame($this->call, $scope->toolContext());
    }

    /** The scope carries the request's own params, continuation keys included. */
    public function testScopeCarriesTheRequestParams(): void
    {
        $params = ['name' => 'x', 'arguments' => ['id' => 1], 'requestState' => 'abc', 'inputResponses' => ['q' => ['action' => 'accept']], '_meta' => ['io.modelcontextprotocol/clientCapabilities' => new \stdClass()]];
        $this->send(['id' => 1, 'method' => 'tools/call', 'params' => $params]);

        self::assertEquals($params, $this->host->scope->params());
        self::assertSame($params['_meta']['io.modelcontextprotocol/clientCapabilities'], $this->host->scope->params()['_meta']['io.modelcontextprotocol/clientCapabilities']);
    }

    /** A call without continuation keys shows none of them in the scope params. */
    public function testScopeParamsHoldNoContinuationKeysWhenAbsent(): void
    {
        $this->send(['id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'x']]);
        $params = $this->host->scope->params();

        self::assertSame(['name' => 'x'], $params);
    }

    /** A scope built without params reports an empty array. */
    public function testScopeParamsDefaultToEmpty(): void
    {
        $scope = new McpCallScope(1, McpServer::LATEST_PROTOCOL, 'tools/call', $this->call, static fn ($id, array $result): array => $result);

        self::assertSame([], $scope->params());
    }

    /** Without a selected revision the scope reports the latest one. */
    public function testScopeRevisionDefaultsToTheLatestProtocol(): void
    {
        $this->send(['id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'x']]);

        self::assertSame(McpServer::LATEST_PROTOCOL, $this->host->scope->revision());
    }

    /** `complete()` builds exactly the response the server sends for that result. */
    public function testCompleteEqualsTheSentResponse(): void
    {
        $result = ['content' => [], 'structuredContent' => ['list' => [], 'map' => new \stdClass()], 'isError' => false];
        $this->host->reply = McpHostReply::result($result);

        $sent = $this->send(['id' => 12, 'method' => 'tools/call', 'params' => ['name' => 'x', 'arguments' => new \stdClass()]]);

        self::assertSame(wp_json_encode($sent), wp_json_encode($this->host->scope->complete($result)));
    }

    /** Malformed calls are refused before the host is asked. */
    public function testMalformedCallsNeverReachTheHost(): void
    {
        self::assertSame(JsonRpc::INVALID_PARAMS, $this->send(['id' => 1, 'method' => 'tools/call', 'params' => []])['error']['code']);
        self::assertSame(JsonRpc::INVALID_PARAMS, $this->send(['id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'x', 'arguments' => 'no']])['error']['code']);
        self::assertNull($this->host->scope);
    }

    /** An empty tool name goes to the host, which decides what it means. */
    public function testEmptyToolNameReachesTheHost(): void
    {
        $this->host->reply = McpHostReply::error(JsonRpc::INVALID_PARAMS, 'Tool not found: ');

        $response = $this->send(['id' => 1, 'method' => 'tools/call', 'params' => ['name' => '', 'arguments' => new \stdClass()]]);

        self::assertSame('', $this->host->calledName);
        self::assertSame(wp_json_encode(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => JsonRpc::INVALID_PARAMS, 'message' => 'Tool not found: ']]), wp_json_encode($response));
    }

    /** A missing or non-string tool name is still refused before the host is asked. */
    public function testMissingOrNonStringToolNameIsRefusedInHostMode(): void
    {
        foreach ([[], ['name' => null], ['name' => 5], ['name' => ['x']]] as $params) {
            $response = $this->send(['id' => 1, 'method' => 'tools/call', 'params' => $params]);
            self::assertSame('tools/call requires a tool name', $response['error']['message']);
        }
        self::assertNull($this->host->scope);
    }

    /** Kit mode keeps refusing an empty tool name. */
    public function testKitModeStillRefusesAnEmptyToolName(): void
    {
        $runner = Kit::boot($this->context())->mcpServer();

        $response = $runner->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => '']], $this->call);

        self::assertSame('tools/call requires a tool name', $response['error']['message']);
    }

    /** A tools/call notification is dropped before the host is asked. */
    public function testToolsCallNotificationSendsNothing(): void
    {
        self::assertNull($this->send(['method' => 'tools/call', 'params' => ['name' => 'x']]));
        self::assertNull($this->host->scope);
    }

    /** Methods other than the tool methods keep the kit answers. */
    public function testOtherMethodsKeepTheKitAnswers(): void
    {
        self::assertSame('bit-demo', $this->send(['id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']])['result']['serverInfo']['name']);
        self::assertEquals(new \stdClass(), $this->send(['id' => 2, 'method' => 'ping'])['result']);
        self::assertSame([], $this->send(['id' => 3, 'method' => 'prompts/list'])['result']['prompts']);
    }

    /** The ToolRunner path sends the same bytes as kit 2.0.2. */
    public function testRunnerPathOutputIsUnchanged(): void
    {
        $this->grant(3, 'manage_options');
        update_option('bit_demo_mcp_settings', ['enabled' => true]);
        add_filter(Contract::toolProvidersHook('bit-demo'), static fn ($p) => array_merge($p, [[
            ['name' => 'list_forms', 'description' => 'Forms.', 'annotations' => ['readonly' => true], 'handler' => static fn () => [['id' => 1]]],
        ]]), 10, 1);
        $runner = Kit::boot($this->context())->mcpServer();

        $list = $runner->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->call);
        $call = $runner->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'list_forms', 'arguments' => new \stdClass()]], $this->call);
        $unknown = $runner->handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'nope']], $this->call);

        self::assertSame(self::RUNNER_SNAPSHOT, wp_json_encode([$list, $call, $unknown]));
    }

    /** Send one JSON-RPC 2.0 message. */
    private function send(array $message): ?array
    {
        return $this->server->handle(array_merge(['jsonrpc' => '2.0'], $message), $this->call);
    }
}

/**
 * A host that records what the server asked and answers with set values.
 *
 * @internal
 */
final class RecordingHost implements McpHostInterface
{
    /** @var list<array<string, mixed>> */
    public array $tools = [];

    public ?McpHostReply $reply = null;

    public ?ToolContext $listedFor = null;

    public ?string $calledName = null;

    /** @var null|array<string, mixed>|object */
    public $calledArguments;

    public ?McpCallScope $scope = null;

    /** Return the set tools and remember the caller. */
    public function tools(ToolContext $call): array
    {
        $this->listedFor = $call;

        return $this->tools;
    }

    /** Remember the call and return the set reply. */
    public function call(string $name, array|object $arguments, McpCallScope $scope): McpHostReply
    {
        $this->calledName = $name;
        $this->calledArguments = $arguments;
        $this->scope = $scope;

        return $this->reply ?? McpHostReply::result(['content' => []]);
    }
}
