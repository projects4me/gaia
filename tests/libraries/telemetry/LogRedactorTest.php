<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Telemetry;

use Gaia\Libraries\Telemetry\LogRedactor;
use Gaia\Libraries\Telemetry\SecureFieldCatalog;
use PHPUnit\Framework\TestCase;

/**
 * The redactor masks deny-listed keys and secure model fields, and truncates long strings.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LogRedactorTest extends TestCase
{
    private function redactor(array $secure = []): LogRedactor
    {
        return new LogRedactor(SecureFieldCatalog::fromNames($secure));
    }

    public function testMasksDenyListedKeysCaseInsensitiveSubstring()
    {
        $redacted = $this->redactor()->redact([
            'password' => 'hunter2',
            'newPassword' => 'x',
            'API_KEY' => 'k',
            'clientSecret' => 's',
            'accessToken' => 't',
            'name' => 'Ada',
        ]);

        $this->assertSame(LogRedactor::MASK, $redacted['password']);
        $this->assertSame(LogRedactor::MASK, $redacted['newPassword']);
        $this->assertSame(LogRedactor::MASK, $redacted['API_KEY']);
        $this->assertSame(LogRedactor::MASK, $redacted['clientSecret']);
        $this->assertSame(LogRedactor::MASK, $redacted['accessToken']);
        $this->assertSame('Ada', $redacted['name']);
    }

    public function testMasksSecureModelFields()
    {
        $redacted = $this->redactor(['requesterIp'])->redact(['RequesterIp' => '10.0.0.1', 'status' => 200]);

        $this->assertSame(LogRedactor::MASK, $redacted['RequesterIp']);
        $this->assertSame(200, $redacted['status']);
    }

    public function testMasksNestedValues()
    {
        $redacted = $this->redactor()->redact([
            'user' => ['name' => 'Ada', 'password' => 'p'],
            'list' => [['token' => 't']],
        ]);

        $this->assertSame(['name' => 'Ada', 'password' => LogRedactor::MASK], $redacted['user']);
        $this->assertSame([['token' => LogRedactor::MASK]], $redacted['list']);
    }

    public function testMasksSecretsInsideObjects()
    {
        $object = new \stdClass();
        $object->email = 'a@b.c';
        $object->password = 'p';

        $redacted = $this->redactor()->redact(['user' => $object]);

        $this->assertSame(['email' => 'a@b.c', 'password' => LogRedactor::MASK], $redacted['user']);
    }

    public function testTruncatesStringsOver8Kb()
    {
        $long = str_repeat('a', LogRedactor::MAX_STRING_BYTES + 10);
        $exact = str_repeat('b', LogRedactor::MAX_STRING_BYTES);

        $redacted = $this->redactor()->redact(['body' => $long, 'exact' => $exact]);

        $this->assertSame(str_repeat('a', LogRedactor::MAX_STRING_BYTES) . LogRedactor::TRUNCATED, $redacted['body']);
        $this->assertSame($exact, $redacted['exact']);
    }

    public function testTruncationKeepsUtf8Valid()
    {
        $long = 'a' . str_repeat('é', LogRedactor::MAX_STRING_BYTES);

        $truncated = $this->redactor()->truncate($long);

        $this->assertTrue(mb_check_encoding($truncated, 'UTF-8'));
        $this->assertLessThanOrEqual(
            LogRedactor::MAX_STRING_BYTES + strlen(LogRedactor::TRUNCATED),
            strlen($truncated)
        );
    }

    public function testCatalogReadsSecureFieldsFromModelMetadata()
    {
        $catalog = new SecureFieldCatalog(APP_PATH . '/app/metadata/model');

        $this->assertTrue($catalog->contains('password'));
        $this->assertTrue($catalog->contains('requesterIp'));
        $this->assertTrue($catalog->contains('tokenHash'));
        $this->assertFalse($catalog->contains('name'));
    }

    public function testCatalogWithoutFolderIsEmpty()
    {
        $this->assertFalse((new SecureFieldCatalog(null))->contains('password'));
    }

    public function testKeyIsMaskedOnlyAsAWholeWord()
    {
        $redactor = $this->redactor();

        foreach (['api_key', 'apiKey', 'KEY', 'private-key', 'apikey'] as $key) {
            $this->assertTrue($redactor->isSensitiveKey($key), $key);
        }
        foreach (['keyword', 'monkey', 'keyboard', 'name'] as $key) {
            $this->assertFalse($redactor->isSensitiveKey($key), $key);
        }
    }

    public function testRedactTextMasksCredentialsInFreeText()
    {
        $redactor = $this->redactor();

        $this->assertSame(
            'Authorization: Bearer ' . LogRedactor::MASK,
            $redactor->redactText('Authorization: Bearer abc.def-ghi')
        );
        $this->assertSame(
            'GET /x?access_token=' . LogRedactor::MASK . '&page=2',
            $redactor->redactText('GET /x?access_token=s3cr3t&page=2')
        );
        $this->assertSame(
            'password: "' . LogRedactor::MASK . '" rejected',
            $redactor->redactText('password: "hunter2" rejected')
        );
        $this->assertSame('SELECT * FROM issues WHERE id = :id', $redactor->redactText('SELECT * FROM issues WHERE id = :id'));
    }

    public function testThrowableMessageIsRedacted()
    {
        $redacted = $this->redactor()->redact(['error' => new \RuntimeException('bad token=abc123')]);

        $this->assertStringStartsWith('RuntimeException: bad token=' . LogRedactor::MASK . ' at ', $redacted['error']);
        $this->assertStringNotContainsString('abc123', $redacted['error']);
    }

    public function testOtherObjectsAreShownByClassNameOnly()
    {
        $model = new class {
            public $password = 'p';

            public function toArray(): array
            {
                throw new \LogicException('toArray must not be called');
            }
        };

        $redacted = $this->redactor()->redact(['model' => $model, 'at' => new \ArrayObject([1])]);

        $this->assertStringStartsWith('[', $redacted['model']);
        $this->assertSame('[ArrayObject]', $redacted['at']);
    }

    public function testDepthBeyondTheLimitIsMarked()
    {
        $nested = 'leaf';
        for ($i = 0; $i <= LogRedactor::MAX_DEPTH + 1; $i++) {
            $nested = ['n' => $nested];
        }

        $this->assertStringContainsString('[max depth]', json_encode($this->redactor()->redact($nested)));
    }
}
