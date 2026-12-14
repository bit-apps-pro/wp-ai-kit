<?php

namespace BitApps\AiKit\Tests\Mcp;

use BitApps\AiKit\Contract;
use BitApps\AiKit\Kit;
use BitApps\AiKit\Mcp\Server\JsonRpc;
use BitApps\AiKit\Mcp\Server\McpCallScope;
use BitApps\AiKit\Mcp\Server\McpEventSinkInterface;
use BitApps\AiKit\Mcp\Server\McpHostCodecInterface;
use BitApps\AiKit\Mcp\Server\McpHostFailureObserverInterface;
use BitApps\AiKit\Mcp\Server\McpHostInterface;
use BitApps\AiKit\Mcp\Server\McpHostReply;
use BitApps\AiKit\Mcp\Server\McpInitRecord;
use BitApps\AiKit\Mcp\Server\McpInitStoreInterface;
use BitApps\AiKit\Mcp\Server\McpServer;
use BitApps\AiKit\Mcp\Server\McpServerOptions;
use BitApps\AiKit\Mcp\Server\RevisionSelector;
use BitApps\AiKit\Tests\TestCase;
use BitApps\AiKit\Tools\ToolContext;

/**
 * The `mcp.request` event sink (kit S5) and `McpCallScope::complete()` on both revisions (spec 4k.0b section N).
 *
 * @internal
 */
final class McpServerEventsTest extends TestCase
{
    private const SESSION = '3f0c2a9e-0000-4000-8000-000000000001';

    private const CLIENT_PARAMS = ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'claude-code', 'version' => '1']];

    private const HTTP = [McpServer::METADATA_TRANSPORT => McpServer::TRANSPORT_HTTP];

    private const STDIO = [McpServer::METADATA_TRANSPORT => McpServer::TRANSPORT_STDIO];

    private EventsSink $sink;

    private EventsHost $host;

    private EventsStore $store;

    private ToolContext $call;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sink = new EventsSink();
        $this->host = new EventsHost();
        $this->store = new EventsStore();
        $this->call = new ToolContext(ToolContext::CHANNEL_MCP, 5);
    }

    /** W-239: `initialize` records the tag map in the adapter's key order, with a null session and the kit's server id. */
    public function testInitializeRecordsTheTagMap(): void
    {
        $this->server()->handle($this->message('initialize', self::CLIENT_PARAMS), $this->call, null, self::HTTP);

        self::assertSame([
            'method'     => 'initialize',
            'transport'  => 'HTTP',
            'server_id'  => 'bit-demo',
            'params'     => ['protocolVersion' => '2025-06-18', 'client_name' => 'claude-code'],
            'request_id' => 1,
            'session_id' => null,
            'revision'   => '2025-11-25',
            'status'     => 'success',
        ], $this->only()['tags']);
        self::assertSame('mcp.request', $this->only()['event']);
        self::assertIsFloat($this->only()['duration']);
    }

    /** W-240: a 2025 message takes `session_id` from the init record, and `params` is an empty list. */
    public function testSessionIdComesFromTheInitRecord(): void
    {
        $this->store->record = new McpInitRecord(self::SESSION, self::CLIENT_PARAMS);

        $this->server()->handle($this->message('tools/list'), $this->call, null, self::HTTP);

        self::assertSame(self::SESSION, $this->only()['tags']['session_id']);
        self::assertSame([], $this->only()['tags']['params']);
        self::assertSame('2025-11-25', $this->only()['tags']['revision']);
    }

    /** W-241, W-261: no record, no store, 2026 and STDIO all give a null session id. */
    public function testSessionIdIsNullWithoutARecord(): void
    {
        $this->server()->handle($this->message('tools/list'), $this->call, null, self::HTTP);
        $this->server(withStore: false)->handle($this->message('tools/list'), $this->call, null, self::HTTP);
        $this->store->record = new McpInitRecord(self::SESSION, self::CLIENT_PARAMS);
        $this->server()->handle($this->message('tools/list', ['_meta' => self::meta2026()]), $this->call, null, self::STDIO);
        $this->server(withStore: false)->handle($this->message('tools/list'), $this->call, null, self::STDIO);

        self::assertSame([null, null, null, null], array_column(array_column($this->sink->events, 'tags'), 'session_id'));
        self::assertSame(['HTTP', 'HTTP', 'STDIO', 'STDIO'], array_column(array_column($this->sink->events, 'tags'), 'transport'));
        self::assertSame(['2025-11-25', '2025-11-25', '2026-07-28', '2025-11-25'], array_column(array_column($this->sink->events, 'tags'), 'revision'));
    }

    /** W-244, W-245: a tool call adds the component tags and the safe params; sensitive argument names are masked. */
    public function testToolCallRecordsComponentAndRedactedArguments(): void
    {
        $this->host->reply = McpHostReply::result(['content' => [['type' => 'text', 'text' => 'ok']], 'isError' => false]);

        $this->server()->handle($this->message('tools/call', ['name' => 'content-read', 'arguments' => ['id' => 4, 'confirm_token' => 'bca_ot_x', 'apiKey' => 'k']]), $this->call, null, self::HTTP);

        $tags = $this->only()['tags'];
        self::assertSame([
            'method', 'transport', 'server_id', 'params', 'request_id', 'session_id', 'revision', 'component_type', 'tool_name', 'status',
        ], array_keys($tags));
        self::assertSame(['name' => 'content-read', 'arguments_count' => 3, 'arguments_keys' => ['id', '[REDACTED]', '[REDACTED]']], $tags['params']);
        self::assertSame(['tool', 'content-read', 'success'], [$tags['component_type'], $tags['tool_name'], $tags['status']]);
        self::assertStringNotContainsString('bca_ot_x', (string) wp_json_encode($tags));
    }

    /** W-117, W-118: missing arguments give no count; an empty object gives a count of 0. */
    public function testArgumentsCountFollowsTheMessage(): void
    {
        $server = $this->server();

        $server->handle($this->message('tools/call', ['name' => 'a']), $this->call, null, self::HTTP);
        $server->handle($this->message('tools/call', ['name' => 'a', 'arguments' => new \stdClass()]), $this->call, null, self::HTTP);

        self::assertSame(['name' => 'a'], $this->sink->events[0]['tags']['params']);
        self::assertSame(['name' => 'a', 'arguments_count' => 0, 'arguments_keys' => []], $this->sink->events[1]['tags']['params']);
    }

    /** W-246: an `isError` result is an error event whose reason is the first text. */
    public function testIsErrorResultIsAnErrorEvent(): void
    {
        $this->host->reply = McpHostReply::result(['content' => [['type' => 'text', 'text' => '[bca_denied] no']], 'isError' => true]);

        $this->server()->handle($this->message('tools/call', ['name' => 'content-delete']), $this->call, null, self::HTTP);

        self::assertSame(['status' => 'error', 'failure_reason' => '[bca_denied] no'], \array_slice($this->only()['tags'], -2, 2, true));
    }

    /** W-248: a host error is an error event with its code and message; an unknown tool has the name only. */
    public function testHostErrorIsAnErrorEvent(): void
    {
        $this->host->reply = McpHostReply::error(JsonRpc::INVALID_PARAMS, 'Tool not found: nope');

        $this->server()->handle($this->message('tools/call', ['name' => 'nope']), $this->call, null, self::HTTP);

        self::assertSame(
            ['component_type' => 'tool', 'tool_name' => 'nope', 'status' => 'error', 'error_code' => -32602, 'failure_reason' => 'Tool not found: nope'],
            \array_slice($this->only()['tags'], 7, null, true)
        );
    }

    /** W-249: a blank tool name has no component tags; a padded name is trimmed in them. */
    public function testComponentNameIsTrimmedAndBlankHasNone(): void
    {
        $server = $this->server();

        $server->handle($this->message('tools/call', ['name' => '  ']), $this->call, null, self::HTTP);
        $server->handle($this->message('tools/call', ['name' => ' a ']), $this->call, null, self::HTTP);

        self::assertArrayNotHasKey('component_type', $this->sink->events[0]['tags']);
        self::assertSame('a', $this->sink->events[1]['tags']['tool_name']);
        self::assertSame(' a ', $this->sink->events[1]['tags']['params']['name']);
    }

    /** W-250, W-251, W-252, W-253: ping, discover, and the resource and prompt reads. */
    public function testOtherMethodsAreRecorded(): void
    {
        $server = $this->server();

        $server->handle($this->message('ping'), $this->call, null, self::HTTP);
        $server->handle($this->message('server/discover', ['_meta' => self::meta2026()]), $this->call, null, self::STDIO);
        $server->handle($this->message('resources/read', ['uri' => 'file:///x']), $this->call, null, self::HTTP);
        $server->handle($this->message('prompts/get', ['name' => 'p']), $this->call, null, self::HTTP);

        $tags = array_column($this->sink->events, 'tags');
        self::assertSame([[], []], [$tags[0]['params'], $tags[1]['params']]);
        self::assertSame('success', $tags[1]['status']);
        self::assertSame(['resource', 'file:///x', -32002], [$tags[2]['component_type'], $tags[2]['resource_uri'], $tags[2]['error_code']]);
        self::assertSame(['prompt', 'p', -32602], [$tags[3]['component_type'], $tags[3]['prompt_name'], $tags[3]['error_code']]);
    }

    /** W-255: every message that is not routed gives no event. */
    public function testUnroutedMessagesGiveNoEvent(): void
    {
        $server = $this->server(codec: new EventsCodec());
        $this->store->requiresInitialize = true;

        $server->handle('not an object', $this->call);
        $server->handle(['jsonrpc' => '1.0', 'id' => 1, 'method' => 'ping'], $this->call);
        $server->handle($this->message('ping', ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2099']]), $this->call, null, self::HTTP);
        $server->handle($this->message('tools/list', ['_meta' => self::meta2026()]), $this->call, null, [McpServer::METADATA_TRANSPORT => McpServer::TRANSPORT_HTTP, McpServer::METADATA_HEADERS => ['mcp-protocol-version' => '2026-07-28']]);
        $server->handle($this->message('tools/list'), $this->call, null, self::STDIO);
        $this->store->requiresInitialize = false;
        $server->handle(['jsonrpc' => '2.0', 'method' => 'ping'], $this->call, null, self::HTTP);
        $server->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $this->call, null, self::HTTP);
        $server->handle($this->message('nope/method'), $this->call, null, self::HTTP);
        $server->handle($this->message('tools/list', ['refuse' => true]), $this->call, null, self::HTTP);

        self::assertSame([], $this->sink->events);
    }

    /** W-123, W-257: a codec that refuses the result gives an error event with the invalid-result reason. */
    public function testRefusedProjectionIsAnInvalidResultEvent(): void
    {
        $codec = new EventsCodec();
        $codec->refuseResults = true;

        $this->server(codec: $codec)->handle($this->message('tools/list'), $this->call, null, self::HTTP);

        self::assertSame(
            ['status' => 'error', 'error_code' => JsonRpc::INTERNAL_ERROR, 'failure_reason' => 'invalid_handler_result', 'error_category' => 'validation'],
            \array_slice($this->only()['tags'], 7, null, true)
        );
    }

    /** An early refused `complete()` must not mark the final event: an accepted final result is a plain success. */
    public function testEarlyRefusalDoesNotLeakIntoAnAcceptedFinalResult(): void
    {
        $this->host->early = true;
        $codec = new EventsCodec();
        $codec->refuseFirstResult = true;

        $this->server(codec: $codec)->handle($this->message('tools/call', ['name' => 'a']), $this->call, null, self::HTTP);

        self::assertSame(['status' => 'success'], \array_slice($this->only()['tags'], 9, null, true));
    }

    /** An early refused `complete()` then a host error: the event shows the host error only. */
    public function testEarlyRefusalDoesNotLeakIntoAHostError(): void
    {
        $this->host->early = true;
        $this->host->reply = McpHostReply::error(JsonRpc::INVALID_PARAMS, 'Tool not found: a');
        $codec = new EventsCodec();
        $codec->refuseFirstResult = true;

        $this->server(codec: $codec)->handle($this->message('tools/call', ['name' => 'a']), $this->call, null, self::HTTP);

        $tags = $this->only()['tags'];
        self::assertSame('Tool not found: a', $tags['failure_reason']);
        self::assertArrayNotHasKey('error_category', $tags);
    }

    /** The refusal state resets for each message: a refused one, then a normal one. */
    public function testRefusalDoesNotCarryToTheNextMessage(): void
    {
        $codec = new EventsCodec();
        $codec->refuseFirstResult = true;
        $server = $this->server(codec: $codec);

        $server->handle($this->message('tools/list'), $this->call, null, self::HTTP);
        $this->host->reply = McpHostReply::error(JsonRpc::INTERNAL_ERROR, 'Internal error: The server produced an invalid result.');
        $server->handle($this->message('tools/call', ['name' => 'a']), $this->call, null, self::HTTP);

        self::assertSame('invalid_handler_result', $this->sink->events[0]['tags']['failure_reason']);
        self::assertSame('Internal error: The server produced an invalid result.', $this->sink->events[1]['tags']['failure_reason']);
        self::assertArrayNotHasKey('error_category', $this->sink->events[1]['tags']);
    }

    /** W-256: a host that throws is answered with the adapter's internal error and the request id, and gets one event. */
    public function testHostThrowAnswersTheInternalErrorAndIsRecordedOnce(): void
    {
        $this->host->throw = new \RuntimeException('boom /var/www');

        $response = $this->server()->handle($this->message('tools/call', ['name' => 'a']), $this->call, null, self::HTTP);

        self::assertSame(JsonRpc::error(1, JsonRpc::INTERNAL_ERROR, 'Internal error: Handler error occurred'), $response);
        self::assertStringNotContainsString('boom', wp_json_encode($response));
        self::assertSame(
            ['component_type' => 'tool', 'tool_name' => 'a', 'status' => 'error', 'error_code' => JsonRpc::INTERNAL_ERROR, 'failure_reason' => 'Internal error: Handler error occurred'],
            \array_slice($this->only()['tags'], 7, null, true)
        );
    }

    /** The sink hears of the throwable before the event, so the host can tag the event. */
    public function testASinkThatObservesHostFailuresGetsTheThrowableBeforeTheEvent(): void
    {
        $sink = new ObservingSink();
        $this->host->throw = new \RuntimeException('boom');

        $this->server(sink: $sink)->handle($this->message('tools/call', ['name' => 'a']), $this->call, null, self::HTTP);

        self::assertSame([$this->host->throw, 'record'], $sink->calls);
    }

    /** A throwing `remember()` gives one `error` event (after the throwable) and the internal error, not a success event too. */
    public function testAThrowingRememberRecordsExactlyOneErrorEvent(): void
    {
        $sink = new ObservingSink();
        $this->store->rememberThrow = new \RuntimeException('write failed');

        $response = $this->server(sink: $sink)->handle($this->message('initialize', self::CLIENT_PARAMS), $this->call, null, self::HTTP);

        self::assertSame(JsonRpc::error(1, JsonRpc::INTERNAL_ERROR, 'Internal error: Handler error occurred'), $response);
        self::assertSame([$this->store->rememberThrow, 'record'], $sink->calls);
        self::assertSame('error', $sink->tags[0]['status']);
    }

    /** A `hostFailed()` that throws still lets `record()` run, and its exception propagates. */
    public function testAThrowingObserverStillGetsTheEventAndPropagates(): void
    {
        $sink = new ObservingSink();
        $sink->observerThrow = new \DomainException('observer bug');
        $this->host->throw = new \RuntimeException('boom');

        try {
            $this->server(sink: $sink)->handle($this->message('tools/call', ['name' => 'a']), $this->call, null, self::HTTP);
            self::fail('The observer exception must propagate.');
        } catch (\DomainException $caught) {
            self::assertSame($sink->observerThrow, $caught);
        }

        self::assertSame(['record'], $sink->calls);
    }

    /** The event on a host throw carries the revision the request ran under. */
    public function testHostThrowEventCarriesTheRoutedRevision(): void
    {
        $this->host->throw = new \RuntimeException('boom');

        $this->server()->handle($this->message('tools/call', ['name' => 'a', '_meta' => self::meta2026()]), $this->call, null, self::STDIO);

        self::assertSame('2026-07-28', $this->only()['tags']['revision']);
    }

    /** A host `tools()` throw answers the same error. */
    public function testAThrowingToolListAnswersTheInternalError(): void
    {
        $this->host->listThrow = new \LogicException('visibility read failed');

        $response = $this->server()->handle($this->message('tools/list'), $this->call, null, self::HTTP);

        self::assertSame(JsonRpc::error(1, JsonRpc::INTERNAL_ERROR, 'Internal error: Handler error occurred'), $response);
        self::assertSame('error', $this->only()['tags']['status']);
    }

    /** An init store that throws on recall answers the same error, with the request id and the throwable handed over. */
    public function testAThrowingInitStoreAnswersTheInternalError(): void
    {
        $sink = new ObservingSink();
        $this->store->recallThrow = new \RuntimeException('delete failed');

        $response = $this->server(sink: $sink)->handle($this->message('tools/list'), $this->call, null, self::HTTP);

        self::assertSame(JsonRpc::error(1, JsonRpc::INTERNAL_ERROR, 'Internal error: Handler error occurred'), $response);
        self::assertSame([$this->store->recallThrow, 'record'], $sink->calls);
    }

    /** A host throw with no sink still answers the internal error. */
    public function testAHostThrowWithoutASinkStillAnswers(): void
    {
        $this->host->throw = new \RuntimeException('boom');

        $response = $this->server(withSink: false)->handle($this->message('tools/call', ['name' => 'a']), $this->call, null, self::HTTP);

        self::assertSame(JsonRpc::INTERNAL_ERROR, $response['error']['code']);
    }

    /** A throw while handling a notification answers nothing and records no event. */
    public function testAHostThrowOnANotificationAnswersNothing(): void
    {
        $this->store->recallThrow = new \RuntimeException('delete failed');

        $response = $this->server()->handle(['jsonrpc' => '2.0', 'method' => 'tools/list'], $this->call, null, self::HTTP);

        self::assertNull($response);
        self::assertSame([], $this->sink->events);
    }

    /** Kit mode keeps today's behaviour: one event, then the same exception propagates. */
    public function testKitModeThrowIsRecordedOnceAndRethrown(): void
    {
        $error = new \RuntimeException('provider failed');
        $provider = static function () use ($error): void {
            throw $error;
        };
        add_filter(Contract::toolProvidersHook('bit-demo'), $provider);
        $server = new McpServer($this->context(), Kit::boot($this->context())->runner(), new McpServerOptions(eventSink: $this->sink));

        try {
            $server->handle($this->message('tools/list'), $this->call);
            self::fail('The exception must propagate.');
        } catch (\RuntimeException $caught) {
            self::assertSame($error, $caught);
        } finally {
            remove_filter(Contract::toolProvidersHook('bit-demo'), $provider);
        }

        self::assertSame(
            ['status' => 'error', 'error_code' => JsonRpc::INTERNAL_ERROR, 'failure_reason' => 'Internal error: Handler error occurred'],
            \array_slice($this->only()['tags'], 7, null, true)
        );
    }

    /** A kit-mode notification gives no event. */
    public function testKitModeNotificationGivesNoEvent(): void
    {
        $server = new McpServer($this->context(), Kit::boot($this->context())->runner(), new McpServerOptions(eventSink: $this->sink));

        self::assertNull($server->handle(['jsonrpc' => '2.0', 'method' => 'ping'], $this->call));
        self::assertSame([], $this->sink->events);
    }

    /** Argument names with `password` are masked. */
    public function testPasswordArgumentNameIsMasked(): void
    {
        $this->server()->handle($this->message('tools/call', ['name' => 'a', 'arguments' => ['user_password' => 'x', 'id' => 1]]), $this->call, null, self::HTTP);

        self::assertSame(['[REDACTED]', 'id'], $this->only()['tags']['params']['arguments_keys']);
    }

    /** A non-scalar `name` or `uri` is not recorded in the params. */
    public function testNonScalarNameAndUriAreNotRecorded(): void
    {
        $this->server()->handle($this->message('resources/read', ['uri' => ['x'], 'name' => ['secret' => 'v']]), $this->call, null, self::HTTP);

        self::assertSame([], $this->only()['tags']['params']);
    }

    /** W-262: a `remember()` error replaces the response, but the event keeps the handler result. */
    public function testRememberErrorDoesNotChangeTheEvent(): void
    {
        $this->store->rememberReply = McpHostReply::error(JsonRpc::INVALID_PARAMS, 'Initialization parameters exceed the 4096 byte session storage limit.');

        $response = $this->server()->handle($this->message('initialize', self::CLIENT_PARAMS), $this->call, null, self::HTTP);

        self::assertSame(JsonRpc::INVALID_PARAMS, $response['error']['code']);
        self::assertSame('success', $this->only()['tags']['status']);
        self::assertArrayNotHasKey('error_code', $this->only()['tags']);
    }

    /** W-258: a sink that throws never changes the response. */
    public function testThrowingSinkKeepsTheResponse(): void
    {
        $plain = $this->server(withSink: false)->handle($this->message('tools/list'), $this->call, null, self::HTTP);
        $this->sink->throws = true;

        $response = $this->server()->handle($this->message('tools/list'), $this->call, null, self::HTTP);

        self::assertSame($plain, $response);
        self::assertSame(1, $this->sink->calls);
    }

    /** W-259: one event per message, even when the host finishes early through `complete()` twice. */
    public function testCompleteDoesNotRecordAnEvent(): void
    {
        $this->host->early = true;

        $this->server()->handle($this->message('tools/call', ['name' => 'a']), $this->call, null, self::HTTP);

        self::assertCount(1, $this->sink->events);
    }

    /** The scope's `complete()` is the exact response `handle()` sends, on 2025 and on 2026, through the decorator and the codec. */
    public function testCompleteEqualsHandleOnBothRevisions(): void
    {
        $this->host->early = true;
        $this->host->reply = McpHostReply::result(['content' => [], 'structuredContent' => ['a', 'b'], 'isError' => false]);
        $server = $this->server(codec: new EventsCodec());

        foreach ([[], ['_meta' => self::meta2026()]] as $extra) {
            $response = $server->handle($this->message('tools/call', ['name' => 'a'] + $extra), $this->call, null, self::STDIO);

            self::assertSame(wp_json_encode($response), wp_json_encode($this->host->completed));
        }

        $first = $this->host->completedAll;
        self::assertArrayNotHasKey('structuredContent', $first[0]['result']);
        self::assertSame('complete', $first[1]['result']['resultType']);
    }

    /** `complete()` on a refusing codec gives the codec's error, like `handle()`. */
    public function testCompleteEqualsHandleWhenTheCodecRefuses(): void
    {
        $this->host->early = true;
        $codec = new EventsCodec();
        $codec->refuseResults = true;

        $response = $this->server(codec: $codec)->handle($this->message('tools/call', ['name' => 'a']), $this->call, null, self::HTTP);

        self::assertSame(JsonRpc::INTERNAL_ERROR, $response['error']['code']);
        self::assertSame(wp_json_encode($response), wp_json_encode($this->host->completed));
    }

    /** A kit-mode server (no host) records the same event; a server with no sink behaves as in 2.0.2. */
    public function testKitModeServerRecordsAndDefaultsKeepTheirBytes(): void
    {
        $server = new McpServer($this->context(), Kit::boot($this->context())->runner(), new McpServerOptions(eventSink: $this->sink));
        $plain = new McpServer($this->context(), Kit::boot($this->context())->runner());
        $message = $this->message('tools/list');

        self::assertSame(wp_json_encode($plain->handle($message, $this->call)), wp_json_encode($server->handle($message, $this->call)));
        self::assertSame('tools/list', $this->only()['tags']['method']);
        self::assertNull(McpServerOptions::defaults()->eventSink());
        self::assertSame($this->sink, (new McpServerOptions(eventSink: $this->sink))->eventSink());
    }

    /** @return array<string, mixed> */
    private static function meta2026(): array
    {
        return ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass()];
    }

    /** @return array{event: string, tags: array<string, mixed>, duration: ?float} */
    private function only(): array
    {
        self::assertCount(1, $this->sink->events);

        return $this->sink->events[0];
    }

    private function server(?McpHostCodecInterface $codec = null, bool $withStore = true, bool $withSink = true, ?McpEventSinkInterface $sink = null): McpServer
    {
        $legacy = ['initialize', 'ping', 'tools/list', 'tools/call', 'resources/read', 'prompts/get'];
        $current = ['ping', 'tools/list', 'tools/call', 'server/discover', 'resources/read', 'prompts/get'];

        return McpServer::forHost($this->context(), $this->host, new McpServerOptions(
            supported: ['2026-07-28', '2025-11-25', '2025-06-18', '2024-11-05'],
            counterOffer: '2025-11-25',
            batches: McpServerOptions::BATCHES_NEVER,
            methods: ['2026-07-28' => $current, '2025-11-25' => $legacy, '2025-06-18' => $legacy, '2024-11-05' => $legacy],
            codec: $codec,
            revisionSelector: new RevisionSelector(),
            initStore: $withStore ? $this->store : null,
            eventSink: $withSink ? ($sink ?? $this->sink) : null
        ));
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
}

/**
 * A sink that keeps what it is given and can throw.
 *
 * @internal
 */
final class EventsSink implements McpEventSinkInterface
{
    /** @var list<array{event: string, tags: array<string, mixed>, duration: ?float}> */
    public array $events = [];

    public int $calls = 0;

    public bool $throws = false;

    /** Keep the event, or throw. */
    public function record(string $event, array $tags, ?float $durationMs): void
    {
        ++$this->calls;
        if ($this->throws) {
            throw new \RuntimeException('listener failed');
        }

        $this->events[] = ['event' => $event, 'tags' => $tags, 'duration' => $durationMs];
    }
}

/**
 * A sink that also takes the host's throwable, and keeps the order of its calls.
 *
 * @internal
 */
final class ObservingSink implements McpEventSinkInterface, McpHostFailureObserverInterface
{
    /** @var list<string|\Throwable> */
    public array $calls = [];

    /** @var list<array<string, mixed>> */
    public array $tags = [];

    public ?\Throwable $observerThrow = null;

    /** Keep the throwable, or throw. */
    public function hostFailed(\Throwable $error): void
    {
        if (null !== $this->observerThrow) {
            throw $this->observerThrow;
        }

        $this->calls[] = $error;
    }

    /** Keep that the event came, and its tags. */
    public function record(string $event, array $tags, ?float $durationMs): void
    {
        $this->calls[] = 'record';
        $this->tags[] = $tags;
    }
}

/**
 * A host with a preset reply; `early` makes it call `complete()` before it returns.
 *
 * @internal
 */
final class EventsHost implements McpHostInterface
{
    public ?McpHostReply $reply = null;

    public bool $early = false;

    public ?\Throwable $throw = null;

    public ?\Throwable $listThrow = null;

    /** @var null|array<string, mixed> */
    public ?array $completed = null;

    /** @var list<array<string, mixed>> */
    public array $completedAll = [];

    /** No tools, or the preset throw. */
    public function tools(ToolContext $call): array
    {
        if (null !== $this->listThrow) {
            throw $this->listThrow;
        }

        return [];
    }

    /** Answer with the preset reply, after an early `complete()` when asked. */
    public function call(string $name, array|object $arguments, McpCallScope $scope): McpHostReply
    {
        if (null !== $this->throw) {
            throw $this->throw;
        }

        $reply = $this->reply ?? McpHostReply::result(['content' => [], 'isError' => false]);
        if ($this->early) {
            $result = ['content' => [], 'structuredContent' => ['a', 'b'], 'isError' => false];
            $this->completed = $scope->complete($result);
            $this->completed = $scope->complete($result);
            $this->completedAll[] = $this->completed;
        }

        return $reply;
    }
}

/**
 * An init store with a preset record and `remember()` reply.
 *
 * @internal
 */
final class EventsStore implements McpInitStoreInterface
{
    public ?McpInitRecord $record = null;

    public ?McpHostReply $rememberReply = null;

    public ?\Throwable $recallThrow = null;

    public ?\Throwable $rememberThrow = null;

    public bool $requiresInitialize = false;

    /** The preset reply. */
    public function remember(array $params): ?McpHostReply
    {
        if (null !== $this->rememberThrow) {
            throw $this->rememberThrow;
        }

        return $this->rememberReply;
    }

    /** The preset record, or the preset throw. */
    public function recall(): ?McpInitRecord
    {
        if (null !== $this->recallThrow) {
            throw $this->recallThrow;
        }

        return $this->record;
    }

    /** The preset rule. */
    public function requiresInitialize(): bool
    {
        return $this->requiresInitialize;
    }
}

/**
 * A codec that decodes plain JSON, refuses a request with `refuse` in its params, and can refuse results.
 *
 * @internal
 */
final class EventsCodec implements McpHostCodecInterface
{
    public bool $refuseResults = false;

    public bool $refuseFirstResult = false;

    /** Decode the body as plain JSON. */
    public function decode(string $raw): array|McpHostReply
    {
        return json_decode($raw, true);
    }

    /** Refuse a request whose params carry `refuse`. */
    public function validate(string $method, array $params, string $revision): ?McpHostReply
    {
        return isset($params['refuse']) ? McpHostReply::error(JsonRpc::INVALID_PARAMS, 'Invalid params') : null;
    }

    /** Refuse every result when asked; otherwise send it as given. */
    public function projectResult(string $method, string $revision, array $result): array|McpHostReply
    {
        if ($this->refuseFirstResult) {
            $this->refuseFirstResult = false;

            return McpHostReply::error(JsonRpc::INTERNAL_ERROR, 'Internal error: The server produced an invalid result.');
        }

        return $this->refuseResults ? McpHostReply::error(JsonRpc::INTERNAL_ERROR, 'Internal error: The server produced an invalid result.') : $result;
    }
}
