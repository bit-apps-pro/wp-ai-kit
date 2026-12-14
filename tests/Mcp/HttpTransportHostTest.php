<?php

namespace BitApps\AiKit\Tests\Mcp;

use BitApps\AiKit\Mcp\Server\JsonRpc;
use BitApps\AiKit\Mcp\Server\McpCallScope;
use BitApps\AiKit\Mcp\Server\McpEventSinkInterface;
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
final class HttpTransportHostTest extends TestCase
{
    private HostTransportHost $host;

    /** @var list<array{0: array<string, mixed>, 1: ?string}> */
    private array $statusCalls = [];

    private HttpTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->host = new HostTransportHost();
        $this->transport = $this->transport(function (array $response, ?string $revision): int {
            $this->statusCalls[] = [$response, $revision];

            return isset($response['error']) ? 418 : 200;
        });
        \AiKitTestState::$currentUser = 5;
    }

    /** Host mode takes the user core resolved and checks no capability, Origin, content type or bearer token. */
    public function testHostModeDoesNoKitAuthentication(): void
    {
        $transport = HttpTransport::forHost($this->context(), McpServer::forHost($this->context(), $this->host), static fn (): int => 200);

        $response = $transport->handle($this->request(
            '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"x"}}',
            ['origin' => 'https://evil.example', 'content-type' => 'text/plain', 'authorization' => 'Bearer nope']
        ));

        self::assertSame(200, $response->get_status());
        self::assertSame(5, $this->host->scope->toolContext()->userId());
        self::assertSame(ToolContext::CHANNEL_MCP, $this->host->scope->toolContext()->channel());
        self::assertNull($this->host->scope->toolContext()->clientRef());
    }

    /** The response carries no header: no Cache-Control, no challenge. */
    public function testResponseHasNoHeaders(): void
    {
        $ok = $this->transport->handle($this->request('{"jsonrpc":"2.0","id":1,"method":"ping"}'));
        $failed = $this->transport->handle($this->request('{"jsonrpc":"2.0","id":2,"method":"nope"}'));

        self::assertSame([], $ok->get_headers());
        self::assertSame([], $failed->get_headers());
    }

    /** The status comes from the map, per response, with the revision the client sent. */
    public function testStatusMapIsAppliedPerResponse(): void
    {
        $ok = $this->transport->handle($this->request('{"jsonrpc":"2.0","id":1,"method":"ping"}', ['mcp-protocol-version' => '2025-06-18']));
        $failed = $this->transport->handle($this->request('{"jsonrpc":"2.0","id":2,"method":"nope"}'));

        self::assertSame(200, $ok->get_status());
        self::assertSame(418, $failed->get_status());
        self::assertSame(['2025-06-18', null], array_column($this->statusCalls, 1));
        self::assertSame(2, $this->statusCalls[1][0]['id']);
    }

    /** Parse errors and unsupported versions also go through the map. */
    public function testKitDecodeErrorsUseTheStatusMap(): void
    {
        $parse = $this->transport->handle($this->request('{nope'));
        $version = $this->transport->handle($this->request('{"jsonrpc":"2.0","id":1,"method":"ping"}', ['mcp-protocol-version' => '1999-01-01']));
        $parseWithRevision = $this->transport->handle($this->request('{nope', ['mcp-protocol-version' => '2025-06-18']));

        self::assertSame(418, $parse->get_status());
        self::assertSame(JsonRpc::PARSE_ERROR, $parse->get_data()['error']['code']);
        self::assertSame(418, $version->get_status());
        self::assertSame(418, $parseWithRevision->get_status());
        self::assertSame([null, '1999-01-01', '2025-06-18'], array_column($this->statusCalls, 1));
    }

    /** A batch under a revision without batches is refused with the status the map gives. */
    public function testBatchRefusalStatusComesFromTheMap(): void
    {
        $response = $this->transport->handle($this->request('[{"jsonrpc":"2.0","id":1,"method":"ping"}]', ['mcp-protocol-version' => '2025-06-18']));

        self::assertSame(418, $response->get_status());
        self::assertSame(JsonRpc::INVALID_REQUEST, $response->get_data()['error']['code']);
        self::assertSame(['2025-06-18'], array_column($this->statusCalls, 1));
    }

    /** A batch is answered with an array and the highest mapped status. */
    public function testBatchUsesTheHighestStatus(): void
    {
        $response = $this->transport->handle($this->request('[{"jsonrpc":"2.0","id":2,"method":"nope"},{"jsonrpc":"2.0","id":1,"method":"ping"}]'));

        self::assertSame(418, $response->get_status());
        self::assertCount(2, $response->get_data());
    }

    /** Notifications are 202 with a null body, never reach the host's tools and the map is not asked. */
    public function testNotificationsAre202WithoutBody(): void
    {
        $response = $this->transport->handle($this->request('{"jsonrpc":"2.0","method":"notifications/initialized"}'));
        $call = $this->transport->handle($this->request('{"jsonrpc":"2.0","method":"tools/call","params":{"name":"x"}}'));

        self::assertSame(202, $response->get_status());
        self::assertNull($response->get_data());
        self::assertSame(202, $call->get_status());
        self::assertNull($call->get_data());
        self::assertNull($this->host->scope);
        self::assertSame([], $this->statusCalls);
    }

    /** The host sees the revision the client sent, and a call with `id: null` still runs. */
    public function testScopeCarriesTheRevision(): void
    {
        $this->transport->handle($this->request('{"jsonrpc":"2.0","id":null,"method":"tools/call","params":{"name":"x"}}', ['mcp-protocol-version' => '2025-06-18']));
        self::assertSame('2025-06-18', $this->host->scope->revision());

        $this->transport->handle($this->request('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"x"}}'));
        self::assertSame(McpServer::LATEST_PROTOCOL, $this->host->scope->revision());
    }

    /** A host owns its route: the kit's `registerRoutes()` refuses. */
    public function testHostModeRefusesToRegisterKitRoutes(): void
    {
        $this->expectException(\LogicException::class);

        $this->transport->registerRoutes();
    }

    /** A transport without a map keeps the kit's authentication, headers and statuses. */
    public function testKitModeStillAuthenticates(): void
    {
        $transport = new HttpTransport($this->context(), McpServer::forHost($this->context(), $this->host));
        \AiKitTestState::$currentUser = 0;

        self::assertSame(401, $transport->authorize($this->request('{}'))->get_error_data()['status']);
    }

    /** A host codec whose `decode()` throws is answered with the internal error (null id, no text) and one event. */
    public function testAThrowingCodecDecodeAnswersTheInternalErrorWithOneEvent(): void
    {
        $sink = new HostTransportSink();
        $options = new McpServerOptions(codec: new ThrowingDecodeCodec(), eventSink: $sink);
        $transport = HttpTransport::forHost($this->context(), McpServer::forHost($this->context(), $this->host, $options), static fn (array $response): int => isset($response['error']) ? 500 : 200);

        $response = $transport->handle($this->request('{"jsonrpc":"2.0","id":1,"method":"ping"}'));

        self::assertSame(500, $response->get_status());
        self::assertSame(JsonRpc::error(null, JsonRpc::INTERNAL_ERROR, 'Internal error: Handler error occurred'), $response->get_data());
        self::assertCount(1, $sink->events);
        self::assertSame('error', $sink->events[0]['status']);
    }

    /** W-256: a host throw is answered by the transport with the adapter's internal error and the request id, one event, no exception text. */
    public function testAHostThrowAnswersTheInternalErrorWithOneEvent(): void
    {
        $sink = new HostTransportSink();
        $this->host->throw = new \RuntimeException('boom /var/www');
        $transport = HttpTransport::forHost($this->context(), McpServer::forHost($this->context(), $this->host, new McpServerOptions(eventSink: $sink)), static fn (array $response): int => isset($response['error']) ? 500 : 200);

        $response = $transport->handle($this->request('{"jsonrpc":"2.0","id":7,"method":"tools/call","params":{"name":"x"}}'));

        self::assertSame(500, $response->get_status());
        self::assertSame(JsonRpc::error(7, JsonRpc::INTERNAL_ERROR, 'Internal error: Handler error occurred'), $response->get_data());
        self::assertStringNotContainsString('boom', wp_json_encode($response->get_data()));
        self::assertCount(1, $sink->events);
        self::assertSame('error', $sink->events[0]['status']);
    }

    /** A host throw on a notification keeps the 202 with no body. */
    public function testAHostThrowOnANotificationIs202(): void
    {
        $this->host->throw = new \RuntimeException('boom');

        $response = $this->transport(static fn (): int => 500)->handle($this->request('{"jsonrpc":"2.0","method":"tools/call","params":{"name":"x"}}'));

        self::assertSame(202, $response->get_status());
        self::assertNull($response->get_data());
    }

    /** A host throw in one batch message answers that message with the error and the others as usual. */
    public function testAHostThrowInABatchAnswersOnlyThatMessage(): void
    {
        $this->host->throw = new \RuntimeException('boom');

        $response = $this->transport(static fn (array $response): int => isset($response['error']) ? 500 : 200)->handle($this->request('[{"jsonrpc":"2.0","id":1,"method":"ping"},{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"x"}}]'));

        self::assertSame(500, $response->get_status());
        self::assertSame([1, 2], array_column($response->get_data(), 'id'));
        self::assertSame(JsonRpc::INTERNAL_ERROR, $response->get_data()[1]['error']['code']);
    }

    /** @param callable(array<string, mixed>, ?string): int $statusFor */
    private function transport(callable $statusFor): HttpTransport
    {
        return HttpTransport::forHost($this->context(), McpServer::forHost($this->context(), $this->host), $statusFor);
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
final class HostTransportHost implements McpHostInterface
{
    public ?McpCallScope $scope = null;

    public ?\Throwable $throw = null;

    /** No tools. */
    public function tools(ToolContext $call): array
    {
        return [];
    }

    /** Remember the scope and answer with an empty result. */
    public function call(string $name, array|object $arguments, McpCallScope $scope): McpHostReply
    {
        if (null !== $this->throw) {
            throw $this->throw;
        }

        $this->scope = $scope;

        return McpHostReply::result(['content' => []]);
    }
}

/**
 * A sink that keeps each event's tags.
 *
 * @internal
 */
final class HostTransportSink implements McpEventSinkInterface
{
    /** @var list<array<string, mixed>> */
    public array $events = [];

    /** Keep the tags. */
    public function record(string $event, array $tags, ?float $durationMs): void
    {
        $this->events[] = $tags;
    }
}

/**
 * A codec whose `decode()` throws.
 *
 * @internal
 */
final class ThrowingDecodeCodec implements McpHostCodecInterface
{
    /** Throw. */
    public function decode(string $raw): array|McpHostReply
    {
        throw new \RuntimeException('codec failed /var/www');
    }

    /** Allow every request. */
    public function validate(string $method, array $params, string $revision): ?McpHostReply
    {
        return null;
    }

    /** Send the result as given. */
    public function projectResult(string $method, string $revision, array $result): array|McpHostReply
    {
        return $result;
    }
}
