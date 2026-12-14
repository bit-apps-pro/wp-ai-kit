<?php

namespace BitApps\AiKit\Tests\Mcp;

use BitApps\AiKit\Mcp\Server\HeaderChecks;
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
 * The 2026-07-28 HTTP header checks, as adapter 0.7.1 does them (spike 4k.0b, every `S3-hdr` case).
 *
 * @internal
 */
final class Revision20260728HeaderTest extends TestCase
{
    private const PROTOCOL_MISMATCH = 'Header mismatch: MCP-Protocol-Version is missing or does not match the request metadata';

    private const BODY_MISMATCH = 'Header mismatch: MCP-Protocol-Version does not match the request body';

    private const METHOD_MISMATCH = 'Header mismatch: Mcp-Method is missing or does not match the request body';

    private const NAME_MISMATCH = 'Header mismatch: Mcp-Name is missing or does not match the request body';

    private const META_REFUSAL = 'Invalid params: 2026 requests require exact protocolVersion and object clientCapabilities metadata.';

    private const TOOL = 'content-list';

    private const LIST_2025 = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];

    private HeaderHost $host;

    private HttpTransport $transport;

    /** @var list<array{0: array<string, mixed>, 1: ?string}> */
    private array $statusCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        \AiKitTestState::$currentUser = 5;
        $this->host = new HeaderHost();
        $this->transport = HttpTransport::forHost($this->context(), $this->server(), function (array $response, ?string $revision): int {
            $this->statusCalls[] = [$response, $revision];

            return self::adapterStatus($response, $revision);
        });
    }

    /** A valid 2026 tools/call passes every header check and reaches the host. */
    public function testValidHeadersReachTheHost(): void
    {
        $response = $this->post($this->callTool(), $this->headers());

        self::assertSame(200, $response->get_status());
        self::assertSame('2026-07-28', $this->host->scope?->revision());
    }

    /** W-012, W-060, W-061: a missing or 2025 protocol header on a 2026 body is a mismatch. */
    public function testProtocolHeaderMustBe2026(): void
    {
        $this->assertMismatch(self::PROTOCOL_MISMATCH, $this->post($this->callTool(), []));
        $this->assertMismatch(self::PROTOCOL_MISMATCH, $this->post($this->callTool(), $this->headers(['mcp-protocol-version' => null])));
        $this->assertMismatch(self::PROTOCOL_MISMATCH, $this->post($this->callTool(), $this->headers(['mcp-protocol-version' => '2025-11-25'])));
    }

    /** W-062: a 2026 header with a 2025 `_meta` revision does not match the body. */
    public function testProtocolHeaderMustMatchTheBody(): void
    {
        $message = $this->callTool(['io.modelcontextprotocol/protocolVersion' => '2025-11-25', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass()]);

        $this->assertMismatch(self::BODY_MISMATCH, $this->post($message, $this->headers()));
    }

    /** W-063 to W-066: Mcp-Method must be the body method, printable ASCII, never base64. */
    public function testMethodHeaderMustBeThePlainBodyMethod(): void
    {
        foreach ([null, 'tools/list', "tools/call\x80", '=?base64?' . base64_encode('tools/call') . '?='] as $method) {
            $this->assertMismatch(self::METHOD_MISMATCH, $this->post($this->callTool(), $this->headers(['mcp-method' => $method])));
        }
    }

    /** W-067, W-068, W-070, W-071: Mcp-Name must be the tool name; bad base64 and an upper-case sentinel do not match. */
    public function testNameHeaderMustBeTheToolName(): void
    {
        foreach ([null, 'other-tool', '=?base64?***?=', '=?BASE64?' . base64_encode(self::TOOL) . '?='] as $name) {
            $this->assertMismatch(self::NAME_MISMATCH, $this->post($this->callTool(), $this->headers(['mcp-name' => $name])));
        }
    }

    /** A non-ASCII Mcp-Name must use base64, even when it equals the body name. */
    public function testNonAsciiNameHeaderMustBeBase64(): void
    {
        $message = $this->callTool();
        $message['params']['name'] = 'café';

        $this->assertMismatch(self::NAME_MISMATCH, $this->post($message, $this->headers(['mcp-name' => 'café'])));
        self::assertSame(200, $this->post($message, $this->headers(['mcp-name' => '=?base64?' . base64_encode('café') . '?=']))->get_status());
    }

    /** Base64 is strict: a stray character in the payload is invalid, though a lenient decoder would skip it. */
    public function testNameHeaderBase64IsStrict(): void
    {
        $noisy = '=?base64?' . base64_encode(self::TOOL) . '*?=';

        $this->assertMismatch(self::NAME_MISMATCH, $this->post($this->callTool(), $this->headers(['mcp-name' => $noisy])));
    }

    /** A tools/call with no name and no Mcp-Name header does not match. */
    public function testMissingNameAndHeaderDoNotMatch(): void
    {
        $message = $this->callTool();
        unset($message['params']['name']);

        $this->assertMismatch(self::NAME_MISMATCH, $this->post($message, $this->headers(['mcp-name' => null])));
    }

    /** W-069: Mcp-Name in its base64 form is decoded and accepted. */
    public function testNameHeaderAcceptsTheBase64Form(): void
    {
        $response = $this->post($this->callTool(), $this->headers(['mcp-name' => '=?base64?' . base64_encode(self::TOOL) . '?=']));

        self::assertSame(200, $response->get_status());
    }

    /** W-072: a method without a name ignores an extra Mcp-Name. */
    public function testNameHeaderIsIgnoredWhereNoNameApplies(): void
    {
        $response = $this->post($this->message('tools/list', []), $this->headers(['mcp-method' => 'tools/list', 'mcp-name' => 'anything']));

        self::assertSame(200, $response->get_status());
    }

    /** W-073: resources/read compares Mcp-Name to the uri; prompts/get to the name. */
    public function testNameHeaderComparesTheUriOrThePromptName(): void
    {
        $read = $this->message('resources/read', ['uri' => 'x://y']);
        $get = $this->message('prompts/get', ['name' => 'p']);

        $this->assertMismatch(self::NAME_MISMATCH, $this->post($read, $this->headers(['mcp-method' => 'resources/read', 'mcp-name' => 'x://z'])));
        $this->assertMismatch(self::NAME_MISMATCH, $this->post($get, $this->headers(['mcp-method' => 'prompts/get', 'mcp-name' => 'q'])));
        self::assertSame('Resource not found: x://y', $this->post($read, $this->headers(['mcp-method' => 'resources/read', 'mcp-name' => 'x://y']))->get_data()['error']['message']);
        self::assertSame('Prompt not found: p', $this->post($get, $this->headers(['mcp-method' => 'prompts/get', 'mcp-name' => 'p']))->get_data()['error']['message']);
    }

    /** W-074: header names are matched in any case. */
    public function testHeaderNamesAreCaseInsensitive(): void
    {
        $headers = ['MCP-PROTOCOL-VERSION' => '2026-07-28', 'mcp-method' => 'tools/call', 'Mcp-Name' => self::TOOL];

        self::assertSame(200, $this->post($this->callTool(), $headers)->get_status());
    }

    /** W-075: a bad Mcp-Method is reported before list client capabilities. */
    public function testHeaderChecksRunBeforeTheMetaCheck(): void
    {
        $message = $this->callTool(['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => []]);

        $this->assertMismatch(self::METHOD_MISMATCH, $this->post($message, $this->headers(['mcp-method' => 'tools/list'])));
        self::assertSame(JsonRpc::error(2, JsonRpc::INVALID_PARAMS, self::META_REFUSAL), $this->post($message, $this->headers())->get_data());
    }

    /** W-188: a 2026 notification with missing headers answers 400 with no body; with valid headers 202. */
    public function testNotificationHeaderMismatchAnswers400WithNoBody(): void
    {
        $notification = ['jsonrpc' => '2.0', 'method' => 'notifications/initialized', 'params' => ['_meta' => $this->meta2026()]];

        $refused = $this->post($notification, ['mcp-protocol-version' => '2026-07-28']);
        $accepted = $this->post($notification, ['mcp-protocol-version' => '2026-07-28', 'mcp-method' => 'notifications/initialized']);

        self::assertSame([400, null], [$refused->get_status(), $refused->get_data()]);
        self::assertSame([202, null], [$accepted->get_status(), $accepted->get_data()]);
    }

    /** W-288: over STDIO a 2026 request has no headers to check, and `_meta` alone is enough. */
    public function testStdioSkipsTheHeaderChecks(): void
    {
        $response = $this->server()->handle($this->callTool(), ToolContext::forCurrentUser(ToolContext::CHANNEL_MCP), null, [McpServer::METADATA_TRANSPORT => McpServer::TRANSPORT_STDIO]);

        self::assertArrayHasKey('result', $response);
    }

    /** The 2025 path never checks the 2026 headers. */
    public function testThe2025PathChecksNoHeader(): void
    {
        self::assertSame(200, $this->post(self::LIST_2025, ['mcp-protocol-version' => '2025-11-25', 'mcp-method' => 'ping'])->get_status());
    }

    /** L2: the host status map gets the selected revision, not the raw header. */
    public function testStatusMapGetsTheSelectedRevision(): void
    {
        $this->post(self::LIST_2025, ['mcp-protocol-version' => '2025-06-18']);
        $this->post($this->callTool(), []);
        $this->post(self::LIST_2025, ['mcp-protocol-version' => '2099-01-01']);

        self::assertSame(['2025-11-25', '2026-07-28', null], array_column($this->statusCalls, 1));
    }

    /** A message the server drops before selecting a revision gets a null revision, not the last one. */
    public function testStatusMapRevisionResetsBetweenMessages(): void
    {
        $this->post($this->callTool(), $this->headers());
        $this->post(['jsonrpc' => '2.0', 'id' => 3, 'method' => 5], ['mcp-protocol-version' => '2026-07-28']);

        self::assertSame(['2026-07-28', null], array_column($this->statusCalls, 1));
    }

    /** The checks are pure: no header bag, no mismatch for a method without a name rule. */
    public function testHeaderChecksArePure(): void
    {
        $message = $this->message('tools/list', []);

        self::assertNull(HeaderChecks::refusal($message, ['mcp-protocol-version' => '2026-07-28', 'mcp-method' => 'tools/list']));
        self::assertInstanceOf(McpHostReply::class, HeaderChecks::refusal($message, []));
    }

    /** Assert a 400 with a -32020 error of this message and no data. */
    private function assertMismatch(string $message, \WP_REST_Response $response): void
    {
        self::assertSame(400, $response->get_status());
        self::assertSame(HeaderChecks::HEADER_MISMATCH, $response->get_data()['error']['code']);
        self::assertSame($message, $response->get_data()['error']['message']);
        self::assertArrayNotHasKey('data', $response->get_data()['error']);
    }

    /** A host server with options that copy adapter 0.7.1. */
    private function server(): McpServer
    {
        $lists = ['resources/list', 'resources/templates/list', 'prompts/list', 'tools/list', 'tools/call', 'resources/read', 'prompts/get'];
        $legacy = array_merge(['initialize', 'ping'], $lists);

        return McpServer::forHost($this->context(), $this->host, new McpServerOptions(
            supported: ['2026-07-28', '2025-11-25', '2025-06-18', '2024-11-05'],
            legacyEcho: ['2025-11-25', '2025-06-18', '2024-11-05'],
            counterOffer: '2025-11-25',
            batches: McpServerOptions::BATCHES_NEVER,
            methods: ['2026-07-28' => $lists, '2025-11-25' => $legacy, '2025-06-18' => $legacy, '2024-11-05' => $legacy],
            revisionSelector: new RevisionSelector(),
        ));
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
            -32002                    => 404,
            JsonRpc::INVALID_PARAMS   => '2026-07-28' === $revision ? 400 : 200,
            default                   => 400,
        };
    }

    /**
     * Valid 2026 headers for the tools/call, with some replaced; a null value drops the header.
     *
     * @param array<string, ?string> $changes
     *
     * @return array<string, string>
     */
    private function headers(array $changes = []): array
    {
        $headers = array_merge(['mcp-protocol-version' => '2026-07-28', 'mcp-method' => 'tools/call', 'mcp-name' => self::TOOL], $changes);

        return array_filter($headers, static fn (?string $value): bool => null !== $value);
    }

    /**
     * 2026 metadata with empty object capabilities.
     *
     * @return array<string, mixed>
     */
    private function meta2026(): array
    {
        return ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass()];
    }

    /**
     * A 2026 tools/call of the tool, with the given `_meta` or valid 2026 metadata.
     *
     * @param null|array<string, mixed> $meta
     *
     * @return array<string, mixed>
     */
    private function callTool(?array $meta = null): array
    {
        return ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => self::TOOL, '_meta' => $meta ?? $this->meta2026()]];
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
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params + ['_meta' => $this->meta2026()]];
    }

    /**
     * Send a message through the host transport with a codec-free kit decode.
     *
     * @param array<string, mixed>  $message
     * @param array<string, string> $headers
     */
    private function post(array $message, array $headers): \WP_REST_Response
    {
        $request = new \WP_REST_Request('POST', '/bit-demo/v1/mcp');
        $request->set_body((string) json_encode($message));
        foreach ($headers as $key => $value) {
            $request->set_header($key, $value);
        }

        return $this->transport->handle($request);
    }
}

/**
 * A host that remembers the scope of its last call.
 *
 * @internal
 */
final class HeaderHost implements McpHostInterface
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
