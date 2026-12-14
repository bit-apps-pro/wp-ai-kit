<?php

namespace BitApps\AiKit\Tests\Mcp;

use BitApps\AiKit\Kit;
use BitApps\AiKit\Mcp\Server\JsonRpc;
use BitApps\AiKit\Mcp\Server\McpCallScope;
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
final class McpServerOptionsTest extends TestCase
{
    private const INSTRUCTIONS = "Bridge rules.\n\nLine two, kept as written.  ";

    private ToolContext $call;

    protected function setUp(): void
    {
        parent::setUp();
        $this->call = new ToolContext(ToolContext::CHANNEL_MCP, 3);
    }

    /** The default options reproduce the kit 2.0.2 output byte for byte, on the runner and on a host. */
    public function testDefaultsMatchTheRecordedKit202Output(): void
    {
        $this->grant(3, 'manage_options');
        update_option('bit_demo_mcp_settings', ['enabled' => true]);
        $runner = Kit::boot($this->context($this->snapshotContext()))->mcpServer();
        $host = McpServer::forHost($this->context($this->snapshotContext()), new NullHost(), McpServerOptions::defaults());
        $expected = trim((string) file_get_contents(__DIR__ . '/fixtures/server-2.0.2-snapshot.json'));

        self::assertSame($expected, $this->snapshot($runner));
        self::assertSame($expected, $this->snapshot($host));
    }

    /** `serverInfo` is sent as given, with no kit keys added or dropped. */
    public function testServerInfoIsSentAsGiven(): void
    {
        $info = ['name' => 'Bit Agent Bridge', 'version' => '0.1.0'];

        $result = $this->initialize($this->server(['serverInfo' => $info]), '2025-11-25')['result'];

        self::assertSame($info, $result['serverInfo']);
        self::assertSame(['protocolVersion', 'capabilities', 'serverInfo', 'instructions'], array_keys($result));
    }

    /** Instructions go out verbatim: no trim, no untrusted-data guidance. */
    public function testInstructionsAreSentVerbatim(): void
    {
        self::assertSame(self::INSTRUCTIONS, $this->initialize($this->server(['instructions' => self::INSTRUCTIONS]), '2025-11-25')['result']['instructions']);
        self::assertSame('', $this->initialize($this->server(['instructions' => '']), '2025-11-25')['result']['instructions']);
    }

    /** Capabilities are sent as given and an empty object stays `{}`. */
    public function testCapabilitiesAreSentAsGivenAndEmptyObjectsStayObjects(): void
    {
        $capabilities = [
            'prompts'   => ['listChanged' => false],
            'resources' => ['subscribe' => false, 'listChanged' => false],
            'tools'     => new \stdClass(),
        ];

        $result = $this->initialize($this->server(['capabilities' => $capabilities]), '2025-11-25')['result'];

        self::assertSame(
            '{"prompts":{"listChanged":false},"resources":{"subscribe":false,"listChanged":false},"tools":{}}',
            wp_json_encode($result['capabilities'])
        );
    }

    /** Legacy revisions are echoed, 2025-03-26 and unknown ones get the counter-offer, 2026 is not negotiable at initialize. */
    public function testLegacyEchoAndCounterOffer(): void
    {
        $server = $this->server($this->adapterOptions());
        $answers = [];
        foreach (['2025-11-25', '2025-06-18', '2024-11-05', '2025-03-26', '2099-01-01', '2026-07-28', ''] as $requested) {
            $answers[$requested] = $this->initialize($server, $requested)['result']['protocolVersion'];
        }

        self::assertSame([
            '2025-11-25' => '2025-11-25',
            '2025-06-18' => '2025-06-18',
            '2024-11-05' => '2024-11-05',
            '2025-03-26' => '2025-11-25',
            '2099-01-01' => '2025-11-25',
            '2026-07-28' => '2025-11-25',
            ''           => '2025-11-25',
        ], $answers);
    }

    /** A host can counter-offer another supported revision. */
    public function testCounterOfferIsConfigurable(): void
    {
        $options = $this->adapterOptions();
        $options['counterOffer'] = '2025-06-18';

        self::assertSame('2025-06-18', $this->initialize($this->server($options), '2025-03-26')['result']['protocolVersion']);
    }

    /** Each revision answers only its own methods, as the adapter does. */
    public function testMethodSetsPerRevision(): void
    {
        $server = $this->server($this->adapterOptions());

        $expected = [
            '2025-11-25' => ['ping' => true, 'initialize' => true, 'logging/setLevel' => false, 'server/discover' => false, 'resources/list' => true, 'resources/templates/list' => true, 'prompts/list' => true, 'tools/list' => true, 'foo/bar' => false],
            '2026-07-28' => ['ping' => false, 'initialize' => false, 'logging/setLevel' => false, 'server/discover' => false, 'resources/list' => true, 'resources/templates/list' => true, 'prompts/list' => true, 'tools/list' => true, 'foo/bar' => false],
        ];

        foreach ($expected as $revision => $methods) {
            foreach ($methods as $method => $answered) {
                $response = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => ['protocolVersion' => '2025-11-25']], $this->call, $revision);

                self::assertSame($answered, !isset($response['error']), "{$revision} {$method}");
                if (!$answered) {
                    self::assertSame([JsonRpc::METHOD_NOT_FOUND, "Method not found: {$method}"], [$response['error']['code'], $response['error']['message']], "{$revision} {$method}");
                }
            }
        }
    }

    /** With default options a direct call for any revision answers the kit's methods, as 2.0.2 did. */
    public function testDefaultOptionsAnswerKitMethodsForAnUnlistedRevision(): void
    {
        $server = McpServer::forHost($this->context(), new NullHost());

        $response = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $this->call, '2099-01-01');

        self::assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', wp_json_encode($response));
    }

    /** Explicit method sets stay strict: an unlisted revision answers nothing. */
    public function testExplicitMethodSetsAnswerNothingForAnUnlistedRevision(): void
    {
        $response = $this->server($this->adapterOptions())->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $this->call, '2099-01-01');

        self::assertSame(JsonRpc::METHOD_NOT_FOUND, $response['error']['code']);
    }

    /** `ping` and `logging/setLevel` still answer `{}` and never `[]`. */
    public function testPingResultStaysAnObject(): void
    {
        $server = $this->server($this->adapterOptions());

        self::assertSame('{"jsonrpc":"2.0","id":4,"result":{}}', wp_json_encode($server->handle(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'ping'], $this->call, '2025-11-25')));
    }

    /** `resources/read` and `prompts/get` answer not-found with the adapter's code per revision. */
    public function testResourceAndPromptNotFoundPerRevision(): void
    {
        $server = $this->server($this->adapterOptions(['resources/read', 'prompts/get']));
        $read = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => ['uri' => 'x://y']];
        $get = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'prompts/get', 'params' => ['name' => 'p']];

        self::assertSame(
            ['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32002, 'message' => 'Resource not found: x://y', 'data' => ['uri' => 'x://y']]],
            $server->handle($read, $this->call, '2025-11-25')
        );
        self::assertSame(
            ['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => 'Resource not found: x://y', 'data' => ['uri' => 'x://y']]],
            $server->handle($read, $this->call, '2026-07-28')
        );
        self::assertSame(
            ['jsonrpc' => '2.0', 'id' => 2, 'error' => ['code' => -32602, 'message' => 'Prompt not found: p']],
            $server->handle($get, $this->call, '2025-11-25')
        );
        self::assertSame(JsonRpc::INVALID_PARAMS, $server->handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'resources/read'], $this->call, '2025-11-25')['error']['code']);
    }

    /** Policy `never` refuses a batch with the adapter text, even with no protocol header. */
    public function testBatchPolicyNeverRefusesEveryBatch(): void
    {
        $transport = $this->transport($this->adapterOptions());
        $batch = '[{"jsonrpc":"2.0","id":1,"method":"ping"}]';

        foreach ([[], ['mcp-protocol-version' => '2025-06-18'], ['mcp-protocol-version' => '2025-11-25']] as $headers) {
            $response = $transport->handle($this->request($batch, $headers));

            self::assertSame(400, $response->get_status(), wp_json_encode($headers));
            self::assertSame(
                ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid Request: The JSON-RPC payload must be one JSON object; batches are not supported.']],
                $response->get_data()
            );
        }
        self::assertSame(200, $transport->handle($this->request('{"jsonrpc":"2.0","id":1,"method":"ping"}'))->get_status());
    }

    /** Policy `upTo2025_03_26` keeps today's rule: allowed with no header or up to that revision. */
    public function testBatchPolicyUpTo20250326KeepsToday(): void
    {
        $transport = $this->transport(['batches' => McpServerOptions::BATCHES_UP_TO_2025_03_26, 'supported' => ['2025-11-25', '2025-06-18', '2025-03-26']]);
        $batch = '[{"jsonrpc":"2.0","id":1,"method":"ping"},{"jsonrpc":"2.0","id":2,"method":"ping"}]';

        self::assertCount(2, $transport->handle($this->request($batch))->get_data());
        self::assertCount(2, $transport->handle($this->request($batch, ['mcp-protocol-version' => '2025-03-26']))->get_data());
        self::assertSame('JSON-RPC batches are not supported in this protocol version.', $transport->handle($this->request($batch, ['mcp-protocol-version' => '2025-06-18']))->get_data()['error']['message']);
    }

    /** The transport asks the options which protocol header values are supported. */
    public function testTransportUsesTheSupportedRevisionsOfTheOptions(): void
    {
        $transport = $this->transport($this->adapterOptions());
        $ping = '{"jsonrpc":"2.0","id":1,"method":"ping"}';

        self::assertSame(400, $transport->handle($this->request($ping, ['mcp-protocol-version' => '2025-03-26']))->get_status());
        self::assertSame(200, $transport->handle($this->request($ping, ['mcp-protocol-version' => '2026-07-28']))->get_status());
        self::assertSame(200, $transport->handle($this->request($ping, ['mcp-protocol-version' => '2025-06-18']))->get_status());
    }

    /** Options that contradict each other are refused when built. */
    public function testInvalidOptionsAreRefused(): void
    {
        $invalid = [
            'no revision'           => ['supported' => []],
            'echo not supported'    => ['legacyEcho' => ['1999-01-01']],
            'counter not supported' => ['counterOffer' => '1999-01-01'],
            'unknown batch policy'  => ['batches' => 'sometimes'],
            'revision w/o methods'  => ['methods' => ['2025-11-25' => ['ping']]],
            'unknown method'        => ['methods' => ['2025-11-25' => ['nope'], '2025-06-18' => [], '2025-03-26' => [], '2024-11-05' => []]],
            'methods for unknown'   => ['methods' => ['2025-11-25' => [], '2025-06-18' => [], '2025-03-26' => [], '2024-11-05' => [], '1999-01-01' => []]],
            'serverInfo w/o name'   => ['serverInfo' => ['version' => '1']],
        ];

        foreach ($invalid as $label => $arguments) {
            try {
                new McpServerOptions(...$arguments);
                self::fail("accepted: {$label}");
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage(), $label);
            }
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function server(array $arguments): McpServer
    {
        return McpServer::forHost($this->context(), new NullHost(), new McpServerOptions(...$arguments));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function transport(array $arguments): HttpTransport
    {
        \AiKitTestState::$currentUser = 3;

        return new HttpTransport($this->context(), $this->server($arguments));
    }

    /** @return array<string, mixed> */
    private function initialize(McpServer $server, string $requested): array
    {
        return $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => $requested]], $this->call);
    }

    /**
     * Options that copy the adapter 0.7.1 identity, revisions and method sets (spike 4k.0b, cases W-001 to W-059).
     *
     * @param list<string> $extraMethods
     *
     * @return array<string, mixed>
     */
    private function adapterOptions(array $extraMethods = []): array
    {
        $lists = ['resources/list', 'resources/templates/list', 'prompts/list', 'tools/list', 'tools/call'];

        return [
            'serverInfo'   => ['name' => 'Bit Agent Bridge', 'version' => '0.1.0'],
            'instructions' => self::INSTRUCTIONS,
            'capabilities' => ['prompts' => ['listChanged' => false], 'resources' => ['subscribe' => false, 'listChanged' => false], 'tools' => ['listChanged' => false]],
            'supported'    => ['2026-07-28', '2025-11-25', '2025-06-18', '2024-11-05'],
            'legacyEcho'   => ['2025-11-25', '2025-06-18', '2024-11-05'],
            'counterOffer' => '2025-11-25',
            'batches'      => McpServerOptions::BATCHES_NEVER,
            'methods'      => [
                '2026-07-28' => array_merge($lists, $extraMethods),
                '2025-11-25' => array_merge(['initialize', 'ping'], $lists, $extraMethods),
                '2025-06-18' => array_merge(['initialize', 'ping'], $lists, $extraMethods),
                '2024-11-05' => array_merge(['initialize', 'ping'], $lists, $extraMethods),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function snapshotContext(): array
    {
        return ['instructions' => 'Bit Demo tools.', 'description' => 'D'];
    }

    /** The responses of the recorded request list, as one JSON string. */
    private function snapshot(McpServer $server): string
    {
        $out = [];
        $id = 0;
        foreach (['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05', '2026-07-28', '2099-01-01'] as $version) {
            $out[] = $server->handle(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => 'initialize', 'params' => ['protocolVersion' => $version]], $this->call);
        }
        foreach (['ping', 'resources/list', 'resources/templates/list', 'prompts/list', 'logging/setLevel', 'server/discover'] as $method) {
            $out[] = $server->handle(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => $method], $this->call);
        }

        return json_encode($out, JSON_UNESCAPED_SLASHES);
    }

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
 * @internal
 */
final class NullHost implements McpHostInterface
{
    public function tools(ToolContext $call): array
    {
        return [];
    }

    public function call(string $name, $arguments, McpCallScope $scope): McpHostReply
    {
        return McpHostReply::result([]);
    }
}
