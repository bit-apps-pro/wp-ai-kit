<?php

namespace BitApps\AiKit\Mcp\Server;

/**
 * The tags of one `mcp.request` event, in adapter 0.7.1's keys, values and order.
 *
 * @internal
 */
final class RequestEventTags
{
    public const EVENT = 'mcp.request';

    public const MASKED = '[REDACTED]';

    /** Failure reason when a host codec refused the result. */
    public const INVALID_RESULT = 'invalid_handler_result';

    /** Params whose scalar value is safe to record. */
    private const SAFE_PARAMS = ['name', 'protocolVersion', 'uri'];

    /** Component tag keys by method: type, name param, tag key of the name. */
    private const COMPONENTS = [
        'tools/call'     => ['tool', 'name', 'tool_name'],
        'prompts/get'    => ['prompt', 'name', 'prompt_name'],
        'resources/read' => ['resource', 'uri', 'resource_uri'],
    ];

    /** Lower-case argument-name parts that mark a secret, matched without `_` and `-`. */
    private const SENSITIVE_PARTS = [
        'password', 'passwd', 'pwd', 'secret', 'token', 'bearer', 'credential', 'private', 'apikey', 'authtoken',
        'accesstoken', 'refreshtoken', 'clientsecret', 'privatekey', 'secretkey', 'authorization', 'authenticate', 'encryption',
    ];

    /**
     * @param array<string, mixed> $params   the request params
     * @param array<string, mixed> $response the JSON-RPC response before any init-store replacement
     *
     * @return array<string, mixed>
     */
    public static function build(string $serverId, string $transport, string $method, mixed $id, array $params, ?string $sessionId, string $revision, array $response, bool $resultRefused): array
    {
        $tags = [
            'method'     => $method,
            'transport'  => $transport,
            'server_id'  => $serverId,
            'params'     => self::safeParams($params),
            'request_id' => $id,
            'session_id' => $sessionId,
            'revision'   => $revision,
        ] + self::component($method, $params) + self::outcome($response);

        if ($resultRefused) {
            $tags['failure_reason'] = self::INVALID_RESULT;
            $tags['error_category'] = 'validation';
        }

        return $tags;
    }

    /**
     * The params an event may show: scalar name, protocolVersion and uri, the client name, and argument names with a count.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private static function safeParams(array $params): array
    {
        $safe = [];
        foreach (self::SAFE_PARAMS as $key) {
            if (isset($params[$key]) && \is_scalar($params[$key])) {
                $safe[$key] = $params[$key];
            }
        }

        $clientName = \is_array($params['clientInfo'] ?? null) ? ($params['clientInfo']['name'] ?? null) : null;
        if (\is_string($clientName)) {
            $safe['client_name'] = $clientName;
        }

        $arguments = $params['arguments'] ?? null;
        $arguments = \is_object($arguments) ? get_object_vars($arguments) : $arguments;
        if (\is_array($arguments)) {
            $safe['arguments_count'] = \count($arguments);
            $safe['arguments_keys'] = array_map(static fn ($key): int|string => self::isSensitive((string) $key) ? self::MASKED : $key, array_keys($arguments));
        }

        return $safe;
    }

    /** Whether an argument name looks like a secret. */
    private static function isSensitive(string $name): bool
    {
        $normalized = strtolower(str_replace(['_', '-'], '', $name));
        foreach (self::SENSITIVE_PARTS as $part) {
            if (str_contains($normalized, $part)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The component tags of a tool, prompt or resource request with a name.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, string>
     */
    private static function component(string $method, array $params): array
    {
        if (!isset(self::COMPONENTS[$method])) {
            return [];
        }

        [$type, $param, $key] = self::COMPONENTS[$method];
        $name = \is_string($params[$param] ?? null) ? trim($params[$param]) : '';

        return '' === $name ? [] : ['component_type' => $type, $key => $name];
    }

    /**
     * The outcome tags: success, a JSON-RPC error, or a result flagged `isError`.
     *
     * @param array<string, mixed> $response
     *
     * @return array<string, mixed>
     */
    private static function outcome(array $response): array
    {
        if (isset($response['error'])) {
            return [
                'status'         => 'error',
                'error_code'     => $response['error']['code'] ?? JsonRpc::INTERNAL_ERROR,
                'failure_reason' => $response['error']['message'] ?? 'Unknown error',
            ];
        }

        $result = (array) ($response['result'] ?? []);
        if (true !== ($result['isError'] ?? null)) {
            return ['status' => 'success'];
        }

        $content = $result['content'] ?? null;
        $first = \is_array($content) ? ($content[0] ?? null) : null;
        $text = \is_array($first) ? ($first['text'] ?? null) : null;

        return ['status' => 'error'] + (\is_string($text) ? ['failure_reason' => $text] : []);
    }
}
