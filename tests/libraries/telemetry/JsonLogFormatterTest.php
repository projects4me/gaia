<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Telemetry;

use Gaia\Libraries\Telemetry\JsonLogFormatter;
use Gaia\Libraries\Telemetry\LoggerFactory;
use Gaia\Libraries\Telemetry\LogRedactor;
use Gaia\Libraries\Telemetry\LogScope;
use Gaia\Libraries\Telemetry\SecureFieldCatalog;
use Gaia\Libraries\Telemetry\TraceContext;
use Phalcon\Logger\Item;
use Phalcon\Logger\Logger;
use PHPUnit\Framework\TestCase;

/**
 * Log entries become one JSON object per line with the fixed fields, the
 * request's correlation id and the caller's redacted context.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JsonLogFormatterTest extends TestCase
{
    /** @var mixed */
    private $savedUser;

    /** @var bool */
    private $hadUser;

    protected function setUp(): void
    {
        $this->hadUser = array_key_exists('currentUser', $GLOBALS);
        $this->savedUser = $GLOBALS['currentUser'] ?? null;
        unset($GLOBALS['currentUser']);
    }

    protected function tearDown(): void
    {
        if ($this->hadUser) {
            $GLOBALS['currentUser'] = $this->savedUser;
        } else {
            unset($GLOBALS['currentUser']);
        }
    }

    private function formatter(?TraceContext $trace = null, array $secure = []): JsonLogFormatter
    {
        return new JsonLogFormatter(
            'gaia-web',
            'application',
            new LogRedactor(SecureFieldCatalog::fromNames($secure)),
            new LogScope($trace)
        );
    }

    private function item(string $message, array $context = [], string $time = '2026-12-13 15:15:00.123456+05:00'): Item
    {
        return new Item($message, 'INFO', Logger::INFO, new \DateTimeImmutable($time), $context);
    }

    public function testWritesTheFixedFieldsAsOneJsonLine()
    {
        $trace = TraceContext::start();

        $line = $this->formatter($trace)->format($this->item("two\nlines"));
        $entry = json_decode($line, true);

        $this->assertStringNotContainsString("\n", $line);
        $this->assertSame('2026-12-13T10:15:00.123Z', $entry['ts']);
        $this->assertSame('info', $entry['level']);
        $this->assertSame("two\nlines", $entry['msg']);
        $this->assertSame('gaia-web', $entry['service']);
        $this->assertSame('application', $entry['logger']);
        $this->assertSame($trace->correlationId(), $entry['correlation_id']);
        $this->assertSame(['ts', 'level', 'msg', 'service', 'logger', 'correlation_id'], array_keys($entry));
    }

    public function testAddsTheSignedInUser()
    {
        $GLOBALS['currentUser'] = (object) ['id' => 'user-1'];

        $entry = json_decode($this->formatter()->format($this->item('hi')), true);

        $this->assertSame('user-1', $entry['user_id']);
    }

    public function testLiftsScopeIdsAndKeepsTheCallerContext()
    {
        $entry = json_decode($this->formatter()->format($this->item('hi', [
            'project_id' => 'p-1',
            'workspace_id' => 'w-1',
            'event' => 'thing.done',
            'count' => 3,
        ])), true);

        $this->assertSame('w-1', $entry['workspace_id']);
        $this->assertSame('p-1', $entry['project_id']);
        $this->assertSame('thing.done', $entry['event']);
        $this->assertSame(3, $entry['count']);
        $this->assertSame(
            ['ts', 'level', 'msg', 'service', 'logger', 'workspace_id', 'project_id', 'event', 'count'],
            array_keys($entry)
        );
    }

    public function testFixedFieldsWinOverContextKeys()
    {
        $entry = json_decode($this->formatter()->format($this->item('hi', ['service' => 'spoofed', 'level' => 'x'])), true);

        $this->assertSame('gaia-web', $entry['service']);
        $this->assertSame('info', $entry['level']);
    }

    public function testRedactsTheContext()
    {
        $entry = json_decode($this->formatter(null, ['resetToken', 'requesterIp'])->format($this->item('login', [
            'password' => 'hunter2',
            'requesterIp' => '10.0.0.1',
            'email' => 'a@b.c',
        ])), true);

        $this->assertSame(LogRedactor::MASK, $entry['password']);
        $this->assertSame(LogRedactor::MASK, $entry['requesterIp']);
        $this->assertSame('a@b.c', $entry['email']);
    }

    public function testLoggerWritesOneJsonObjectPerLine()
    {
        $stream = tempnam(sys_get_temp_dir(), 'gaia-log');
        $factory = new LoggerFactory(
            'stdout',
            'gaia-cli',
            new LogRedactor(SecureFieldCatalog::fromNames([])),
            new LogScope(TraceContext::start()),
            $stream
        );

        $logger = $factory->create('db', '/nonexistent/db.log');
        $logger->info('first', ['secretValue' => 's']);
        $logger->error('second');
        unset($logger);

        $lines = file($stream, FILE_IGNORE_NEW_LINES);
        unlink($stream);

        $this->assertCount(2, $lines);
        $first = json_decode($lines[0], true);
        $second = json_decode($lines[1], true);
        $this->assertSame('first', $first['msg']);
        $this->assertSame('gaia-cli', $first['service']);
        $this->assertSame('db', $first['logger']);
        $this->assertSame(LogRedactor::MASK, $first['secretValue']);
        $this->assertSame('error', $second['level']);
        $this->assertSame($first['correlation_id'], $second['correlation_id']);
    }

    public function testFileTargetKeepsThePlainTextFile()
    {
        $file = tempnam(sys_get_temp_dir(), 'gaia-log');
        $factory = new LoggerFactory(
            'file',
            'gaia-web',
            new LogRedactor(SecureFieldCatalog::fromNames([])),
            new LogScope(null),
            '/nonexistent/stream'
        );

        $logger = $factory->create('application', $file);
        $logger->info('plain text');
        unset($logger);

        $content = (string) file_get_contents($file);
        unlink($file);

        $this->assertStringContainsString('plain text', $content);
        $this->assertNull(json_decode(trim($content), true));
        $this->assertTrue($factory->logsBindValues());
    }

    public function testUnknownTargetFallsBackToStdout()
    {
        $factory = new LoggerFactory(
            'syslog',
            'gaia-web',
            new LogRedactor(SecureFieldCatalog::fromNames([])),
            new LogScope(null)
        );

        $this->assertSame(LoggerFactory::TARGET_STDOUT, $factory->target());
        $this->assertFalse($factory->logsBindValues());
    }
}
