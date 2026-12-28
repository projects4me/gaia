<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\HookSecret;
use Gaia\Libraries\Integrations\Webhooks\CallbackUrl;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookDocumentMasker;
use PHPUnit\Framework\TestCase;

/**
 * Tests the callback URL check and masking of remote webhooks (Integrations D-016).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CallbackUrlTest extends TestCase
{
    private const CONNECTION = 'c-1';
    private const SECRET = 'abc123';

    private function hash(): string
    {
        return HookSecret::hash(self::SECRET);
    }

    public function testTheConnectionsHookUrlIsAccepted()
    {
        $this->assertNull(CallbackUrl::problem('https://gaia.example.com/api/v1/integrationhook?connection=c-1&secret=abc123', self::CONNECTION, $this->hash()));
        $this->assertNull(CallbackUrl::problem('HTTPS://gaia.example.com:8443/api/v1/integrationhook?secret=abc123&connection=c-1', self::CONNECTION, $this->hash()));
    }

    public function testAUrlThatIsNotAbsoluteHttpsIsRefused()
    {
        $urls = [
            'not a string' => [['https://gaia.example.com']],
            'empty' => [''],
            'host-less' => ['/api/v1/integrationhook?connection=c-1&secret=abc123'],
            'scheme-relative' => ['//gaia.example.com/api/v1/integrationhook?connection=c-1&secret=abc123'],
            'http' => ['http://gaia.example.com/api/v1/integrationhook?connection=c-1&secret=abc123'],
            'user info' => ['https://u:p@gaia.example.com/api/v1/integrationhook?connection=c-1&secret=abc123'],
            'fragment' => ['https://gaia.example.com/api/v1/integrationhook?connection=c-1&secret=abc123#x'],
            'whitespace' => ['https://gaia.example.com/api/v1/integrationhook?connection=c-1&secret=abc 123'],
            'too long' => ['https://gaia.example.com/api/v1/integrationhook?connection=c-1&secret=abc123&x=' . str_repeat('a', 2048)],
        ];
        foreach ($urls as $case => [$url]) {
            $this->assertSame(CallbackUrl::NOT_HTTPS, CallbackUrl::problem($url, self::CONNECTION, $this->hash()), $case);
        }
    }

    public function testAnotherPathIsRefused()
    {
        foreach (['/api/v1/integrationhook/', '/api/v1/other', '', '/x/api/v1/integrationhook'] as $path) {
            $this->assertSame(CallbackUrl::WRONG_PATH, CallbackUrl::problem("https://gaia.example.com{$path}?connection=c-1&secret=abc123", self::CONNECTION, $this->hash()));
        }
    }

    public function testAnotherConnectionIsRefused()
    {
        $this->assertSame(CallbackUrl::WRONG_CONNECTION, CallbackUrl::problem('https://gaia.example.com/api/v1/integrationhook?connection=c-2&secret=abc123', self::CONNECTION, $this->hash()));
    }

    public function testAWrongOrMissingSecretIsRefused()
    {
        $base = 'https://gaia.example.com/api/v1/integrationhook?connection=c-1';
        $this->assertSame(CallbackUrl::WRONG_SECRET, CallbackUrl::problem($base . '&secret=nope', self::CONNECTION, $this->hash()));
        $this->assertSame(CallbackUrl::WRONG_SECRET, CallbackUrl::problem($base . '&secret=abc123', self::CONNECTION, null));
    }

    public function testAQueryWithOtherMissingOrRepeatedKeysIsRefused()
    {
        $base = 'https://gaia.example.com/api/v1/integrationhook?';
        $queries = [
            'secret=abc123',
            'connection=c-1',
            'connection=c-1&secret[]=abc123',
            'connection=c-1&+secret=abc123',
            'connection=c-1&%20secret=abc123',
            'connection=c-1&%73ecret=abc123',
            'connection=c-1&secret=abc123&secret=abc123',
            'connection=c-1&secret=abc123&x=1',
            'connection=c-1&secret=abc123&',
        ];
        foreach ($queries as $query) {
            $this->assertSame(CallbackUrl::EXTRA_QUERY, CallbackUrl::problem($base . $query, self::CONNECTION, $this->hash()), $query);
        }
    }

    public function testMaskHidesOnlyTheSecret()
    {
        $this->assertSame(
            'https://gaia.example.com/api/v1/integrationhook?connection=c-1&secret=***',
            CallbackUrl::mask('https://gaia.example.com/api/v1/integrationhook?connection=c-1&secret=abc123')
        );
        $this->assertSame('https://h/p?secret=***&a=1#f', CallbackUrl::mask('https://h/p?secret=abc&a=1#f'));
        $this->assertSame('https://h/p?secret=***&secret=***', CallbackUrl::mask('https://h/p?secret[]=a&%73ecret=b'));
        $this->assertSame('https://h/p?secret=***&secret=***', CallbackUrl::mask('https://h/p?+secret=a&%20secret=b'));
        $this->assertSame('https://h/p?connection=c-1', CallbackUrl::mask('https://h/p?connection=c-1'));
        $this->assertNull(CallbackUrl::mask(null));
    }

    public function testTheMaskerHidesWebhookSecretsAndIncludedConnectionSecrets()
    {
        $document = RemoteWebhookDocumentMasker::maskDocument([
            'data' => [[
                'type' => 'integrationwebhook',
                'id' => 'w1',
                'attributes' => ['callbackUrl' => 'https://h/api/v1/integrationhook?connection=c-1&secret=abc123', 'handshakeSecret' => 'sbx1:x', 'scope' => 'b1'],
            ]],
            'included' => [[
                'type' => 'integrationconnection',
                'id' => 'c-1',
                'attributes' => ['hookSecret' => 'hash', 'name' => 'C'],
            ]],
        ]);

        $this->assertSame(['callbackUrl' => 'https://h/api/v1/integrationhook?connection=c-1&secret=***', 'scope' => 'b1'], $document['data'][0]['attributes']);
        $this->assertArrayNotHasKey('hookSecret', $document['included'][0]['attributes']);
    }
}
