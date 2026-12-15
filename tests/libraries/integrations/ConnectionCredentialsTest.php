<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectionDocumentMasker;
use Gaia\Libraries\Integrations\ConnectionFields;
use Gaia\Libraries\Utils\SettingsCipher;
use PHPUnit\Framework\TestCase;

/**
 * Tests the connection credential, field and masking rules (Integrations D-003).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectionCredentialsTest extends TestCase
{
    private function cipher(): SettingsCipher
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            $this->markTestSkipped('libsodium is not available in this PHP runtime');
        }

        return new SettingsCipher(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    }

    public function testEachSecretIsEncryptedOnItsOwn()
    {
        $cipher = $this->cipher();
        $sealed = (new ConnectionCredentials($cipher))->seal(['token' => 'valid-token', 'webhookSecret' => 'w'], []);

        $this->assertSame(['token', 'webhookSecret'], array_keys($sealed));
        $this->assertTrue(SettingsCipher::isEncrypted($sealed['token']));
        $this->assertSame('valid-token', $cipher->decrypt($sealed['token']));
        $this->assertSame('w', $cipher->decrypt($sealed['webhookSecret']));
    }

    public function testAnEmptyOrMaskedValueKeepsTheStoredSecret()
    {
        $credentials = new ConnectionCredentials($this->cipher());
        $stored = $credentials->seal(['token' => 'one'], []);

        $this->assertSame($stored, $credentials->seal(['token' => ''], $stored));
        $this->assertSame($stored, $credentials->seal(['token' => null], $stored));
        $this->assertSame($stored, $credentials->seal(['token' => ['isSet' => true]], $stored));
        $this->assertSame($stored, $credentials->seal([], $stored));
    }

    public function testANewValueReplacesTheStoredOneAndKeepsTheOthers()
    {
        $cipher = $this->cipher();
        $credentials = new ConnectionCredentials($cipher);
        $stored = $credentials->seal(['token' => 'one', 'webhookSecret' => 'two'], []);
        $next = $credentials->seal(['token' => 'three'], $stored);

        $this->assertSame('three', $cipher->decrypt($next['token']));
        $this->assertSame($stored['webhookSecret'], $next['webhookSecret']);
    }

    public function testACiphertextFromAClientIsRefusedUnlessItIsTheStoredOne()
    {
        $credentials = new ConnectionCredentials($this->cipher());
        $stored = $credentials->seal(['token' => 'one'], []);
        $other = $credentials->seal(['token' => 'two'], []);

        $this->assertSame($stored, $credentials->seal(['token' => $stored['token']], $stored));
        $this->expectExceptionMessage(ConnectionCredentials::PLAIN_ONLY);
        $credentials->seal(['token' => $other['token']], $stored);
    }

    public function testWithoutAKeyASecretCannotBeSaved()
    {
        $this->expectExceptionMessage(ConnectionCredentials::NO_KEY);
        (new ConnectionCredentials(new SettingsCipher('')))->seal(['token' => 'x'], []);
    }

    public function testDecodeTakesObjectsAndJsonAndRefusesListsAndScalars()
    {
        $this->assertSame([], ConnectionCredentials::decode(null));
        $this->assertSame(['a' => 1], ConnectionCredentials::decode('{"a":1}'));
        $this->assertSame(['a' => 1], ConnectionCredentials::decode((object) ['a' => 1]));
        $this->assertNull(ConnectionCredentials::decode('[1,2]'));
        $this->assertNull(ConnectionCredentials::decode('nope'));
        $this->assertNull(ConnectionCredentials::decode(5));
    }

    public function testTheMaskShowsOnlyWhichSecretsAreSet()
    {
        $this->assertSame(['token' => ['isSet' => true]], ConnectionCredentials::mask('{"token":"gaia.enc.v1:abc"}'));
        $this->assertSame([], ConnectionCredentials::mask('{}'));
        $this->assertSame([], ConnectionCredentials::mask('garbage'));
    }

    public function testTheDocumentMaskerHidesCredentialsOfConnectionsOnly()
    {
        $document = ['data' => [
            ['type' => 'Integrationconnection', 'attributes' => ['name' => 'a', 'credentials' => '{"token":"CIPHER"}']],
            ['type' => 'workspace', 'attributes' => ['credentials' => 'untouched']],
        ], 'included' => ['type' => 'integrationconnection', 'attributes' => ['credentials' => '{"token":"CIPHER"}']]];

        $masked = ConnectionDocumentMasker::maskDocument($document);

        $this->assertSame(['token' => ['isSet' => true]], $masked['data'][0]['attributes']['credentials']);
        $this->assertSame('untouched', $masked['data'][1]['attributes']['credentials']);
        $this->assertSame(['token' => ['isSet' => true]], $masked['included']['attributes']['credentials']);
        $this->assertStringNotContainsString('CIPHER', json_encode($masked));
    }

    public function testFieldsAreCheckedAgainstTheConnectorsDescription()
    {
        $description = (new FakeConnector())->describe();
        $fields = new ConnectionFields();
        $good = ['baseUrl' => 'https://fake.example.com'];

        $this->assertNull($fields->problem($description, $good, ['token']));
        $this->assertSame('config', $fields->problem($description, [], ['token'])[0]);
        $this->assertSame('config', $fields->problem($description, ['baseUrl' => 'ftp://x'], ['token'])[0]);
        $this->assertSame('config', $fields->problem($description, $good + ['extra' => 1], ['token'])[0]);
        $this->assertSame('config', $fields->problem($description, $good + ['token' => 'x'], ['token'])[0]);
        $this->assertSame('credentials', $fields->problem($description, $good, [])[0]);
        $this->assertSame('credentials', $fields->problem($description, $good, ['token', 'baseUrl'])[0]);
    }
}
