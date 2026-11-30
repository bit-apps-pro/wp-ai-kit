<?php

namespace BitApps\AiKit\Tests\Mcp;

use BitApps\AiKit\Mcp\OAuth\ClientLogos;
use BitApps\AiKit\Tests\TestCase;

/**
 * The consent screen's app logo follows where the code goes, never the name.
 *
 * @internal
 */
final class ClientLogosTest extends TestCase
{
    public function testAnAppsOwnSiteOrSchemeShowsItsLogo(): void
    {
        self::assertSame('claude', ClientLogos::match('https://claude.ai/api/mcp/auth_callback')['key'] ?? null);
        self::assertSame('chatgpt', ClientLogos::match('https://chatgpt.com/connector_platform_oauth_redirect')['key'] ?? null);
        self::assertSame('cursor', ClientLogos::match('cursor://anysphere.cursor-mcp/oauth/callback')['key'] ?? null);
        self::assertSame('vscode', ClientLogos::match('vscode://vscode.github-authentication/did-authenticate')['key'] ?? null);
        self::assertSame('claude', ClientLogos::match('https://claude.ai/api/mcp/auth_callback', 'claude.ai')['key'] ?? null);
    }

    public function testAnythingElseGetsThePlaceholder(): void
    {
        self::assertNull(ClientLogos::match('http://127.0.0.1:33418/callback'), 'a loopback redirect is any local program');
        self::assertNull(ClientLogos::match('https://claude.ai.evil.example/callback'), 'a lookalike host');
        self::assertNull(ClientLogos::match('http://claude.ai/callback'), 'not https');
        self::assertNull(ClientLogos::match('https://claude.ai/callback', 'evil.example'), 'published elsewhere');
    }
}
