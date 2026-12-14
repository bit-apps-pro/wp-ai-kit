<?php

namespace BitApps\AiKit\Mcp\Server;

/**
 * What an MCP server says about itself and which messages it accepts.
 *
 * `defaults()` is exactly the kit's own behaviour. A host plugin passes its own
 * identity, instructions, capabilities, revisions, batch policy and method sets
 * through `McpServer::forHost()`. Values given here are sent as written: an empty
 * JSON object must be a `\stdClass`, because an empty PHP array encodes as `[]`.
 */
final class McpServerOptions
{
    /** No JSON-RPC batch is accepted, whatever the protocol header says (or does not say). */
    public const BATCHES_NEVER = 'never';

    /** Batches are accepted with no protocol header or up to `McpServer::LAST_BATCHING_PROTOCOL`. */
    public const BATCHES_UP_TO_2025_03_26 = 'upTo2025_03_26';

    public const BATCH_REFUSED_MESSAGE = 'Invalid Request: The JSON-RPC payload must be one JSON object; batches are not supported.';

    public const KIT_METHODS = ['initialize', 'ping', 'tools/list', 'tools/call', 'resources/list', 'resources/templates/list', 'prompts/list', 'logging/setLevel'];

    /** The `server/discover` capabilities when none are given: no list ever changes. */
    public const DISCOVER_CAPABILITIES = [
        'prompts'   => ['listChanged' => false],
        'resources' => ['listChanged' => false],
        'tools'     => ['listChanged' => false],
    ];

    public const SERVER_DISCOVER = 'server/discover';

    private const BATCH_REFUSED_BY_REVISION_MESSAGE = 'JSON-RPC batches are not supported in this protocol version.';

    /** Methods a host may switch on; the two reads always answer "not found", and `server/discover` needs a revision selector. */
    private const KNOWN_METHODS = [...self::KIT_METHODS, 'resources/read', 'prompts/get', self::SERVER_DISCOVER];

    /** @var list<string> */
    private array $legacyEcho;

    /** @var array<string, list<string>> */
    private array $methods;

    /** @var list<string> methods answered for a revision outside `supported` */
    private array $unlistedMethods;

    /**
     * @param null|array<string, mixed>        $serverInfo       the `serverInfo` object as sent; null builds it from the plugin context
     * @param null|string                      $instructions     sent verbatim; null is the plugin's text plus the untrusted-data guidance
     * @param null|array<string, mixed>        $capabilities     sent as given; null is the kit's capabilities
     * @param list<string>                     $supported        revisions the server serves
     * @param null|list<string>                $legacyEcho       revisions echoed at `initialize` (never 2026-07-28); null echoes every supported one except 2026-07-28
     * @param string                           $counterOffer     answer to an `initialize` for any other revision
     * @param string                           $batches          `BATCHES_NEVER` or `BATCHES_UP_TO_2025_03_26`
     * @param null|array<string, list<string>> $methods          methods answered per supported revision; null gives every revision the kit's methods
     * @param null|McpHostCodecInterface       $codec            the host's decoder, validator and result projection (host mode only); null keeps the kit's
     * @param null|RevisionSelector            $revisionSelector chooses each message's revision from its `_meta` and headers; null keeps the transport's
     * @param null|McpInitStoreInterface       $initStore        keeps 2025 `initialize` params for later requests (needs `revisionSelector`); null keeps none
     * @param null|McpEventSinkInterface       $eventSink        receives one `mcp.request` event per routed request; null records none
     */
    public function __construct(
        private ?array $serverInfo = null,
        private ?string $instructions = null,
        private ?array $capabilities = null,
        private array $supported = McpServer::SUPPORTED_PROTOCOLS,
        ?array $legacyEcho = null,
        private string $counterOffer = McpServer::LATEST_PROTOCOL,
        private string $batches = self::BATCHES_UP_TO_2025_03_26,
        ?array $methods = null,
        private ?McpHostCodecInterface $codec = null,
        private ?RevisionSelector $revisionSelector = null,
        private ?McpInitStoreInterface $initStore = null,
        private ?McpEventSinkInterface $eventSink = null
    ) {
        $this->legacyEcho = $legacyEcho ?? array_values(array_diff($supported, [RevisionSelector::REVISION_2026_07_28]));
        $this->methods = $methods ?? array_fill_keys($supported, self::KIT_METHODS);
        $this->unlistedMethods = null === $methods ? self::KIT_METHODS : [];
        $this->assertConsistent();
    }

    /** The kit's own behaviour. */
    public static function defaults(): self
    {
        return new self();
    }

    /** @return null|array<string, mixed> */
    public function serverInfo(): ?array
    {
        return $this->serverInfo;
    }

    public function instructions(): ?string
    {
        return $this->instructions;
    }

    /** @return null|array<string, mixed> */
    public function capabilities(): ?array
    {
        return $this->capabilities;
    }

    /** The host's codec, if any. */
    public function codec(): ?McpHostCodecInterface
    {
        return $this->codec;
    }

    /** The per-message revision selector, if any. */
    public function revisionSelector(): ?RevisionSelector
    {
        return $this->revisionSelector;
    }

    /** The 2025 initialize record store, if any. */
    public function initStore(): ?McpInitStoreInterface
    {
        return $this->initStore;
    }

    /** The event sink, if any. */
    public function eventSink(): ?McpEventSinkInterface
    {
        return $this->eventSink;
    }

    public function supports(string $revision): bool
    {
        return \in_array($revision, $this->supported, true);
    }

    /** The revision an `initialize` for `$requested` is answered with. */
    public function negotiate(string $requested): string
    {
        return \in_array($requested, $this->legacyEcho, true) ? $requested : $this->counterOffer;
    }

    public function answers(string $method, string $revision): bool
    {
        return \in_array($method, $this->methods[$revision] ?? $this->unlistedMethods, true);
    }

    /** Whether a batch is accepted when the request names this protocol revision (null or '' when it names none). */
    public function allowsBatches(?string $revision): bool
    {
        return self::BATCHES_NEVER !== $this->batches && McpServer::allowsBatches($revision);
    }

    /** The error text for a refused batch. */
    public function batchRefusedMessage(): string
    {
        return self::BATCHES_NEVER === $this->batches ? self::BATCH_REFUSED_MESSAGE : self::BATCH_REFUSED_BY_REVISION_MESSAGE;
    }

    private function assertConsistent(): void
    {
        if ([] === $this->supported) {
            throw new \InvalidArgumentException('At least one protocol revision must be supported.');
        }

        $this->assertSubset($this->legacyEcho, 'legacyEcho');
        $this->assertLegacyEcho();
        $this->assertSubset([$this->counterOffer], 'counterOffer');
        $this->assertSubset($this->revisionSelector?->revisions() ?? [], 'revisionSelector');

        if (null !== $this->initStore && null === $this->revisionSelector) {
            throw new \InvalidArgumentException('An init store needs a revision selector: the lifecycle depends on the selected revision.');
        }

        if (!\in_array($this->batches, [self::BATCHES_NEVER, self::BATCHES_UP_TO_2025_03_26], true)) {
            throw new \InvalidArgumentException("Unknown batch policy: {$this->batches}");
        }

        if (null !== $this->serverInfo && !\is_string($this->serverInfo['name'] ?? null)) {
            throw new \InvalidArgumentException('serverInfo needs a string name.');
        }

        $this->assertMethods();
    }

    /** 2026-07-28 has no `initialize`, so it is never echoed there. */
    private function assertLegacyEcho(): void
    {
        if (\in_array(RevisionSelector::REVISION_2026_07_28, $this->legacyEcho, true)) {
            throw new \InvalidArgumentException('legacyEcho cannot name 2026-07-28: it has no initialize.');
        }
    }

    /** @param list<string> $revisions */
    private function assertSubset(array $revisions, string $option): void
    {
        $unsupported = array_diff($revisions, $this->supported);
        if ([] !== $unsupported) {
            throw new \InvalidArgumentException("{$option} names unsupported revisions: " . implode(', ', $unsupported));
        }
    }

    private function assertMethods(): void
    {
        $revisions = array_keys($this->methods);
        if ([] !== array_diff($this->supported, $revisions) || [] !== array_diff($revisions, $this->supported)) {
            throw new \InvalidArgumentException('Give a method list for every supported revision, and only for those.');
        }

        foreach ($this->methods as $revision => $methods) {
            $unknown = array_diff($methods, self::KNOWN_METHODS);
            if ([] !== $unknown) {
                throw new \InvalidArgumentException("Unknown methods for {$revision}: " . implode(', ', $unknown));
            }

            if (\in_array(self::SERVER_DISCOVER, $methods, true)) {
                $this->assertDiscoverAllowed($revision);
            }
        }
    }

    /** `server/discover` needs a revision selector and exists only in 2026-07-28. */
    private function assertDiscoverAllowed(string $revision): void
    {
        if (null === $this->revisionSelector) {
            throw new \InvalidArgumentException('server/discover needs a revision selector.');
        }

        if (RevisionSelector::REVISION_2026_07_28 !== $revision) {
            throw new \InvalidArgumentException('server/discover is answered only for revision 2026-07-28.');
        }
    }
}
