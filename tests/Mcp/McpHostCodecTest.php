<?php

namespace BitApps\AiKit\Tests\Mcp;

use BitApps\AiKit\Kit;
use BitApps\AiKit\Mcp\Server\JsonRpc;
use BitApps\AiKit\Mcp\Server\McpCallScope;
use BitApps\AiKit\Mcp\Server\McpHostCodecInterface;
use BitApps\AiKit\Mcp\Server\McpHostInterface;
use BitApps\AiKit\Mcp\Server\McpHostReply;
use BitApps\AiKit\Mcp\Server\McpServer;
use BitApps\AiKit\Mcp\Server\McpServerOptions;
use BitApps\AiKit\Mcp\Transport\HttpTransport;
use BitApps\AiKit\Tests\TestCase;
use BitApps\AiKit\Tools\ToolContext;

/**
 * @internal
 */
final class McpHostCodecTest extends TestCase
{
    private RecordingCodec $codec;

    private CodecHost $host;

    private McpServer $server;

    private HttpTransport $transport;

    /** @var list<array{0: array<string, mixed>, 1: ?string}> */
    private array $statusCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->codec = new RecordingCodec();
        $this->host = new CodecHost();
        $this->server = McpServer::forHost($this->context(), $this->host, new McpServerOptions(codec: $this->codec));
        $this->transport = HttpTransport::forHost($this->context(), $this->server, function (array $response, ?string $revision): int {
            $this->statusCalls[] = [$response, $revision];

            return isset($response['error']) ? 422 : 200;
        });
        \AiKitTestState::$currentUser = 5;
    }

    /** The raw body goes to decode() once, and the server handles what it returns. */
    public function testDecodeReplacesTheKitDecoder(): void
    {
        $this->codec->decoded = ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'decoded']];

        $response = $this->transport->handle($this->request('not json at all'));

        self::assertSame(['not json at all'], $this->codec->decodeCalls);
        self::assertSame('decoded', $this->host->calledName);
        self::assertSame(4, $response->get_data()['id']);
        self::assertSame(200, $response->get_status());
    }

    /** A decode error is sent as given, with the host's status, and nothing is routed. */
    public function testDecodeErrorIsSentAsGiven(): void
    {
        $this->codec->decoded = McpHostReply::error(JsonRpc::PARSE_ERROR, 'Parse error: Invalid JSON: Syntax error', ['raw' => 1]);

        $response = $this->transport->handle($this->request('{"jsonrpc":', ['mcp-protocol-version' => '2025-06-18']));

        self::assertSame(
            ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => JsonRpc::PARSE_ERROR, 'message' => 'Parse error: Invalid JSON: Syntax error', 'data' => ['raw' => 1]]],
            $response->get_data()
        );
        self::assertSame(422, $response->get_status());
        self::assertSame('2025-06-18', $this->statusCalls[0][1]);
        self::assertSame([], $this->codec->validateCalls);
        self::assertNull($this->host->calledName);
    }

    /** A decoder that answers with a result reply is a host bug. */
    public function testDecodeResultReplyIsRefused(): void
    {
        $this->codec->decoded = McpHostReply::result(['content' => []]);

        $this->expectException(\LogicException::class);

        $this->transport->handle($this->request('{}'));
    }

    /** A decoded list is a batch: it follows the batch policy and gets one response per message. */
    public function testDecodedListIsABatch(): void
    {
        $this->codec->decoded = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping'],
        ];

        $batch = $this->transport->handle($this->request('[{}]'));
        $refused = $this->transport->handle($this->request('[{}]', ['mcp-protocol-version' => '2025-06-18']));

        self::assertSame([1, 2], array_column($batch->get_data(), 'id'));
        self::assertSame(JsonRpc::INVALID_REQUEST, $refused->get_data()['error']['code']);
    }

    /** An object with the key "0" is one invalid message, never a batch. */
    public function testObjectWithZeroKeyIsNotABatch(): void
    {
        $this->codec->decoded = [0 => ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'a']]];

        $response = $this->transport->handle($this->request('{"0":{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"a"}}}'));

        self::assertNull($this->host->calledName);
        self::assertNull($response->get_data());
    }

    /** A codec that decodes to an empty array gets Invalid Request, not 202. */
    public function testEmptyDecodedArrayIsInvalidRequest(): void
    {
        foreach (['[]', '{}'] as $body) {
            $this->codec->decoded = [];

            $response = $this->transport->handle($this->request($body));

            self::assertSame(JsonRpc::INVALID_REQUEST, $response->get_data()['error']['code'], $body);
            self::assertSame(422, $response->get_status(), $body);
        }
    }

    /** A batch of 20 is framed; 21 is refused. */
    public function testBatchLimitIsTwenty(): void
    {
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];

        $this->codec->decoded = array_fill(0, 20, $message);
        $ok = $this->transport->handle($this->request('[' . implode(',', array_fill(0, 20, '{}')) . ']'));
        $this->codec->decoded = array_fill(0, 21, $message);
        $refused = $this->transport->handle($this->request('[' . implode(',', array_fill(0, 21, '{}')) . ']'));

        self::assertCount(20, $ok->get_data());
        self::assertSame(JsonRpc::INVALID_REQUEST, $refused->get_data()['error']['code']);
    }

    /** The kit decoder frames representative bodies as 2.0.2 did. */
    public function testKitDecoderFramingIsUnchanged(): void
    {
        $single = '{"jsonrpc":"2.0","id":1,"method":"ping"}';
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];

        self::assertSame(['ok' => true, 'batch' => false, 'messages' => [$message], 'error' => null], JsonRpc::decode($single));
        self::assertSame(['ok' => true, 'batch' => true, 'messages' => [$message, $message], 'error' => null], JsonRpc::decode(" [{$single},{$single}]"));
        self::assertFalse(JsonRpc::decode('{"0":' . $single . '}')['batch']);
        self::assertSame(JsonRpc::PARSE_ERROR, JsonRpc::decode('{')['error']['error']['code']);
        self::assertSame(JsonRpc::INVALID_REQUEST, JsonRpc::decode('[]')['error']['error']['code']);
        self::assertSame(JsonRpc::INVALID_REQUEST, JsonRpc::decode('3')['error']['error']['code']);
        self::assertSame('At most 20 messages per batch.', JsonRpc::decode('[' . implode(',', array_fill(0, 21, $single)) . ']')['error']['error']['message']);
        self::assertTrue(JsonRpc::decode('[' . implode(',', array_fill(0, 20, $single)) . ']')['ok']);
    }

    /** A decode refusal that carries the request id answers with that id; without one it answers null. */
    public function testDecodeRefusalKeepsTheRequestId(): void
    {
        $this->codec->decoded = McpHostReply::error(JsonRpc::INVALID_REQUEST, 'Invalid Request', null, 7);
        $withId = $this->transport->handle($this->request('{}'));
        $this->codec->decoded = McpHostReply::error(JsonRpc::INVALID_REQUEST, 'Invalid Request');
        $withoutId = $this->transport->handle($this->request('{}'));

        self::assertSame(7, $withId->get_data()['id']);
        self::assertArrayHasKey('id', $withoutId->get_data());
        self::assertNull($withoutId->get_data()['id']);
    }

    /** An empty method in host mode reaches the host codec's validate() and its refusal is sent with the id. */
    public function testEmptyMethodReachesTheHostCodec(): void
    {
        $this->codec->refusal = McpHostReply::error(JsonRpc::INVALID_REQUEST, 'Invalid Request: method');

        $response = $this->server->handle(['jsonrpc' => '2.0', 'id' => 9, 'method' => ''], $this->call());

        self::assertSame([['', [], McpServer::LATEST_PROTOCOL]], $this->codec->validateCalls);
        self::assertSame(9, $response['id']);
        self::assertSame('Invalid Request: method', $response['error']['message']);
    }

    /** An empty method that the host codec accepts is an unknown method. */
    public function testEmptyMethodTheCodecAcceptsIsMethodNotFound(): void
    {
        $response = $this->server->handle(['jsonrpc' => '2.0', 'id' => 9, 'method' => ''], $this->call());

        self::assertSame(JsonRpc::METHOD_NOT_FOUND, $response['error']['code']);
        self::assertSame(9, $response['id']);
    }

    /** validate() runs once per request, before routing, with the method, params and revision. */
    public function testValidateRunsOnceBeforeRouting(): void
    {
        $this->server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'x', 'arguments' => ['a' => 1]]], $this->call(), '2025-06-18');

        self::assertSame([['tools/call', ['name' => 'x', 'arguments' => ['a' => 1]], '2025-06-18']], $this->codec->validateCalls);
        self::assertSame('x', $this->host->calledName);
    }

    /** A validation refusal is sent as given and the method never runs; its text wins over the kit's own checks. */
    public function testValidationRefusalIsSentAsGiven(): void
    {
        $this->codec->refusal = McpHostReply::error(JsonRpc::INVALID_PARAMS, 'Invalid params: /params/name: Required field is missing.');

        $call = $this->server->handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => []], $this->call());

        self::assertSame(['jsonrpc' => '2.0', 'id' => 3, 'error' => ['code' => JsonRpc::INVALID_PARAMS, 'message' => 'Invalid params: /params/name: Required field is missing.']], $call);
        self::assertNull($this->host->calledName);
        self::assertSame([], $this->codec->projectCalls);
    }

    /** Unknown methods and notifications are never validated. */
    public function testUnroutedMessagesAreNotValidated(): void
    {
        $unknown = $this->server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'nope'], $this->call());
        $notification = $this->server->handle(['jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => []], $this->call());

        self::assertSame(JsonRpc::METHOD_NOT_FOUND, $unknown['error']['code']);
        self::assertNull($notification);
        self::assertSame([], $this->codec->validateCalls);
    }

    /** projectResult() runs once on every kit-built result, and its output is what is sent. */
    public function testProjectResultShapesKitResults(): void
    {
        $this->codec->projection = static fn (array $result): array => ['projected' => array_keys($result)];

        $list = $this->server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->call(), '2025-06-18');
        $init = $this->server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']], $this->call());

        self::assertSame(['projected' => ['tools']], $list['result']);
        self::assertSame(['projected' => ['protocolVersion', 'capabilities', 'serverInfo', 'instructions']], $init['result']);
        self::assertSame(['tools/list', 'initialize'], array_column($this->codec->projectCalls, 0));
        self::assertSame(['2025-06-18', McpServer::LATEST_PROTOCOL], array_column($this->codec->projectCalls, 1));
    }

    /** A host result is projected once; `scope->complete()` returns the same projected response that is sent. */
    public function testProjectResultShapesHostResultsAndScopeCompletion(): void
    {
        $this->codec->projection = static fn (array $result): array => $result + ['structuredContent' => new \stdClass()];

        $sent = $this->server->handle(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => 'x']], $this->call());

        self::assertSame(['content' => [], 'structuredContent' => '{}'], ['content' => $sent['result']['content'], 'structuredContent' => wp_json_encode($sent['result']['structuredContent'])]);
        self::assertCount(1, $this->codec->projectCalls);
        self::assertSame(['tools/call', McpServer::LATEST_PROTOCOL, ['content' => []]], $this->codec->projectCalls[0]);
        self::assertSame(wp_json_encode($sent), wp_json_encode($this->host->scope->complete(['content' => []])));
    }

    /** Errors are never projected. */
    public function testErrorsAreNotProjected(): void
    {
        $this->host->reply = McpHostReply::error(-32000, 'host says no');

        $this->server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'x']], $this->call());
        $this->server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'nope'], $this->call());

        self::assertSame([], $this->codec->projectCalls);
    }

    /** W-085, W-123: a codec that refuses a result gets a JSON-RPC error with the request id, from the kit and from `scope->complete()`. */
    public function testCodecCanRefuseAResult(): void
    {
        $refusal = McpHostReply::error(-32603, 'The server produced an invalid result.');
        $this->codec->projection = static fn (array $result): McpHostReply => $refusal;

        $kit = $this->server->handle(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'ping'], $this->call());
        $host = $this->server->handle(['jsonrpc' => '2.0', 'id' => 8, 'method' => 'tools/call', 'params' => ['name' => 'x']], $this->call());

        self::assertSame(JsonRpc::error(7, -32603, 'The server produced an invalid result.'), $kit);
        self::assertSame(JsonRpc::error(8, -32603, 'The server produced an invalid result.'), $host);
        self::assertSame(JsonRpc::error(8, -32603, 'The server produced an invalid result.'), $this->host->scope->complete(['content' => []]));
    }

    /** Over HTTP the refusal is a JSON body with the id and the host's status; a batch refuses only the item that failed. */
    public function testRefusedResultKeepsTheBodyAndTheStatusMapping(): void
    {
        $this->codec->projection = static fn (array $result): array|McpHostReply => isset($result['content']) ? McpHostReply::error(-32603, 'The server produced an invalid result.') : $result;
        $this->codec->decoded = ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'x']];

        $single = $this->transport->handle($this->request('{}'));

        self::assertSame(JsonRpc::error(4, -32603, 'The server produced an invalid result.'), $single->get_data());
        self::assertSame(422, $single->get_status());

        $this->codec->decoded = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'x']],
        ];
        $batch = $this->transport->handle($this->request('[{}]'))->get_data();

        self::assertSame([1, 2], array_column($batch, 'id'));
        self::assertArrayHasKey('result', $batch[0]);
        self::assertSame(-32603, $batch[1]['error']['code']);
    }

    /** An empty projection is sent as `{}`: an MCP result is always a JSON object. */
    public function testEmptyProjectionIsAnObject(): void
    {
        $response = $this->server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $this->call());

        self::assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', wp_json_encode($response));
        self::assertSame([['ping', McpServer::LATEST_PROTOCOL, []]], $this->codec->projectCalls);
    }

    /** A codec belongs to host mode: a runner server refuses it. */
    public function testRunnerServerRefusesACodec(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new McpServer($this->context(), Kit::boot($this->context())->runner(), new McpServerOptions(codec: $this->codec));
    }

    /** Without a codec, a host server keeps the kit decoder and sends results unchanged. */
    public function testWithoutCodecTheKitDecoderStays(): void
    {
        $transport = HttpTransport::forHost($this->context(), McpServer::forHost($this->context(), $this->host), static fn (): int => 200);

        $parse = $transport->handle($this->request('{nope'));
        $ping = $transport->handle($this->request('{"jsonrpc":"2.0","id":1,"method":"ping"}'));

        self::assertSame(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => JsonRpc::PARSE_ERROR, 'message' => 'Parse error']], $parse->get_data());
        self::assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', wp_json_encode($ping->get_data()));
        self::assertSame([], $this->codec->decodeCalls);
    }

    /** The caller of every server call. */
    private function call(): ToolContext
    {
        return new ToolContext(ToolContext::CHANNEL_MCP, 5);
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
 * A codec that records each hook call and answers with set values.
 *
 * @internal
 */
final class RecordingCodec implements McpHostCodecInterface
{
    /** @var array<int|string, mixed>|McpHostReply */
    public array|McpHostReply $decoded = [];

    public ?McpHostReply $refusal = null;

    /** @var null|\Closure(array<string, mixed>): array<string, mixed> */
    public ?\Closure $projection = null;

    /** @var list<string> */
    public array $decodeCalls = [];

    /** @var list<array{0: string, 1: array<string, mixed>, 2: string}> */
    public array $validateCalls = [];

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    public array $projectCalls = [];

    /** Record the body and return the set decoding. */
    public function decode(string $raw): array|McpHostReply
    {
        $this->decodeCalls[] = $raw;

        return $this->decoded;
    }

    /** Record the request and return the set refusal. */
    public function validate(string $method, array $params, string $revision): ?McpHostReply
    {
        $this->validateCalls[] = [$method, $params, $revision];

        return $this->refusal;
    }

    /** Record the result and return the set projection of it. */
    public function projectResult(string $method, string $revision, array $result): array|McpHostReply
    {
        $this->projectCalls[] = [$method, $revision, $result];

        return null === $this->projection ? $result : ($this->projection)($result);
    }
}

/**
 * A host that remembers its last call and answers with a set reply.
 *
 * @internal
 */
final class CodecHost implements McpHostInterface
{
    public ?string $calledName = null;

    public ?McpCallScope $scope = null;

    public ?McpHostReply $reply = null;

    /** No tools. */
    public function tools(ToolContext $call): array
    {
        return [];
    }

    /** Remember the call and return the set reply. */
    public function call(string $name, array|object $arguments, McpCallScope $scope): McpHostReply
    {
        $this->calledName = $name;
        $this->scope = $scope;

        return $this->reply ?? McpHostReply::result(['content' => []]);
    }
}
