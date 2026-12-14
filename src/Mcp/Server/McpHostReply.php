<?php

namespace BitApps\AiKit\Mcp\Server;

/**
 * What a host answers to a call: a finished result or a JSON-RPC error.
 */
final class McpHostReply
{
    /**
     * @param null|array<string, mixed>                           $result
     * @param null|array{code: int, message: string, data: mixed} $error
     */
    private function __construct(private ?array $result, private ?array $error, private int|string|null $requestId = null) {}

    /**
     * A finished result, sent as given.
     *
     * @param array<string, mixed> $result
     */
    public static function result(array $result): self
    {
        return new self($result, null);
    }

    /** A JSON-RPC error; `data` is left out when null; `$requestId` is what a `decode()` refusal answers with. */
    public static function error(int $code, string $message, mixed $data = null, int|string|null $requestId = null): self
    {
        return new self(null, ['code' => $code, 'message' => $message, 'data' => $data], $requestId);
    }

    /**
     * The JSON-RPC response for this reply in the given call.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public function toResponse(McpCallScope $scope): array
    {
        if (null !== $this->error) {
            return $this->errorResponse($scope->id());
        }

        return $scope->complete((array) $this->result);
    }

    /**
     * The JSON-RPC error response for a refusal; a result reply cannot refuse.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public function errorResponse(mixed $id): array
    {
        if (null === $this->error) {
            throw new \LogicException('A codec refusal must be an McpHostReply::error().');
        }

        return JsonRpc::error($id, $this->error['code'], $this->error['message'], $this->error['data']);
    }

    /**
     * The JSON-RPC error response for a codec decode refusal, with the request id the codec gave.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public function decodeRefusalResponse(): array
    {
        return $this->errorResponse($this->requestId);
    }
}
