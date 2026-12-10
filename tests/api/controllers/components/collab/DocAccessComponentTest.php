<?php

namespace Gaia\Tests\Controller\Components\Collab;

use Gaia\MVC\REST\Controllers\Components\Collab\CollabNotifier;
use Gaia\MVC\REST\Controllers\Components\Collab\DocAccessComponent;
use PHPUnit\Framework\TestCase;
use Phalcon\Events\Event;

/**
 * Unit tests for the collab doc-access notifications (transport stubbed).
 */
class DocAccessComponentTest extends TestCase
{
    private $calls;

    /**
     * Whether $GLOBALS['settings'] existed before the test, and its value, so tearDown puts it back.
     */
    private $hadSettings;
    private $previousSettings;

    protected function setUp(): void
    {
        $this->calls = array();
        // CollabNotifier prefers the loaded settings over the environment. Once the suite has loaded them they hold
        // this machine's collab url and secret, so each test starts from settings whose collab url and secret are
        // empty (the notifier then falls back to the environment) and drives the notifier through the environment.
        $this->hadSettings = array_key_exists('settings', $GLOBALS);
        $this->previousSettings = $this->hadSettings ? $GLOBALS['settings'] : null;
        $this->useCollabSettings('', '');
        putenv('COLLAB_URL=http://collab.test/');
        putenv('COLLAB_SECRET=s3cret');
    }

    protected function tearDown(): void
    {
        putenv('COLLAB_URL');
        putenv('COLLAB_SECRET');
        if ($this->hadSettings) {
            $GLOBALS['settings'] = $this->previousSettings;
        } else {
            unset($GLOBALS['settings']);
        }
    }

    private function useCollabSettings($url, $secret)
    {
        $GLOBALS['settings'] = new \Phalcon\Config\Config(array('collab' => array('url' => $url, 'secret' => $secret)));
    }

    private function component($client = null)
    {
        $client = $client ?: function ($url, $options) {
            $this->calls[] = array($url, $options);
        };
        return new DocAccessComponent(new CollabNotifier($client));
    }

    private function fire($component, $method, $model)
    {
        $component->$method(new Event('rest:' . $method, null), null, $model);
    }

    public function testLockedIsSentOnceWithSecret()
    {
        $this->fire($this->component(), 'afterUpdate', (object) array(
            'id' => 'doc-1',
            'audit' => array('locked' => array('old' => false, 'new' => true)),
        ));
        $this->assertCount(1, $this->calls);
        $this->assertSame('http://collab.test/internal/docs/doc-1/access', $this->calls[0][0]);
        $this->assertSame('s3cret', $this->calls[0][1]['headers']['X-Collab-Secret']);
        $this->assertSame(array('reason' => 'locked'), $this->calls[0][1]['json']);
    }

    public function testUnlockedIsSent()
    {
        $this->fire($this->component(), 'afterUpdate', (object) array(
            'id' => 'doc-1',
            'audit' => array('locked' => array('old' => true, 'new' => false)),
        ));
        $this->assertCount(1, $this->calls);
        $this->assertSame('unlocked', $this->calls[0][1]['json']['reason']);
    }

    public function testDeleteIsSent()
    {
        $this->fire($this->component(), 'afterDelete', (object) array('id' => 'doc-1'));
        $this->assertCount(1, $this->calls);
        $this->assertSame('deleted', $this->calls[0][1]['json']['reason']);
    }

    public function testOtherFieldChangesSendNothing()
    {
        $this->fire($this->component(), 'afterUpdate', (object) array(
            'id' => 'doc-1',
            'audit' => array('title' => array('old' => 'a', 'new' => 'b')),
        ));
        $this->assertCount(0, $this->calls);
    }

    public function testUnchangedLockSendsNothing()
    {
        $this->fire($this->component(), 'afterUpdate', (object) array(
            'id' => 'doc-1',
            'audit' => array('locked' => array('old' => true, 'new' => true)),
        ));
        $this->assertCount(0, $this->calls);
    }

    public function testNothingIsSentWithoutUrl()
    {
        putenv('COLLAB_URL');
        $this->fire($this->component(), 'afterDelete', (object) array('id' => 'doc-1'));
        $this->assertCount(0, $this->calls);
    }

    public function testEmptySecretDisablesNotifications()
    {
        putenv('COLLAB_SECRET');
        $component = $this->component();
        $this->fire($component, 'afterDelete', (object) array('id' => 'doc-1'));
        $this->assertCount(0, $this->calls);
    }

    public function testSavedSettingsWinOverTheEnvironment()
    {
        $this->useCollabSettings('http://saved.test/', 'saved-secret');
        $this->fire($this->component(), 'afterDelete', (object) array('id' => 'doc-1'));
        $this->assertCount(1, $this->calls);
        $this->assertSame('http://saved.test/internal/docs/doc-1/access', $this->calls[0][0]);
        $this->assertSame('saved-secret', $this->calls[0][1]['headers']['X-Collab-Secret']);
    }

    public function testTransportExceptionDoesNotThrow()
    {
        $component = $this->component(function () {
            throw new \RuntimeException('down');
        });
        $notifier = new CollabNotifier(function () {
            throw new \RuntimeException('down');
        });
        $this->assertFalse($notifier->notifyAccessChanged('doc-1', 'deleted'));
        $this->fire($component, 'afterDelete', (object) array('id' => 'doc-1'));
        $this->assertTrue(true);
    }

    public function testServerErrorDoesNotThrow()
    {
        $client = new class {
            public function post($url, $options)
            {
                throw new \GuzzleHttp\Exception\ServerException(
                    'boom',
                    new \GuzzleHttp\Psr7\Request('POST', $url),
                    new \GuzzleHttp\Psr7\Response(503)
                );
            }
        };
        $notifier = new CollabNotifier($client);
        $this->assertFalse($notifier->notifyAccessChanged('doc-1', 'deleted'));
    }
}
