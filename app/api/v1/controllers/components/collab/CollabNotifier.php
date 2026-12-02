<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Collab;

/**
 * This class tells the collab server that access to a doc changed, so it
 * re-checks its open connections. Failures are logged and swallowed so the
 * REST write is never rolled back or delayed past the short timeout.
 *
 * @class   CollabNotifier
 * @package Gaia\MVC\REST\Controllers\Components\Collab
 */
class CollabNotifier
{
    const REASON_LOCKED = 'locked';
    const REASON_UNLOCKED = 'unlocked';
    const REASON_DELETED = 'deleted';

    /**
     * Optional injectable HTTP client (Guzzle client or a callable).
     *
     * @var  mixed
     * @type mixed
     */
    protected $httpClient;

    /**
     * Creates a notifier, optionally with a test HTTP client.
     *
     * @param  mixed $httpClient Guzzle client, or callable receiving (url, options).
     * @method __construct
     * @return void
     */
    public function __construct($httpClient = null)
    {
        $this->httpClient = $httpClient;
    }

    /**
     * Whether a collab server is configured.
     *
     * @method isEnabled
     * @return bool
     */
    public function isEnabled()
    {
        return $this->baseUrl() !== '' && $this->secret() !== '';
    }

    /**
     * Posts an access change for a doc. Returns false when notifications are
     * off, the input is invalid or the call failed; never throws.
     *
     * @param  string $docId  The doc id.
     * @param  string $reason locked, unlocked or deleted.
     * @method notifyAccessChanged
     * @return bool
     */
    public function notifyAccessChanged($docId, $reason)
    {
        global $logger;

        $reasons = array(self::REASON_LOCKED, self::REASON_UNLOCKED, self::REASON_DELETED);
        if (!$this->isEnabled() || (string) $docId === '' || !in_array($reason, $reasons, true)) {
            return false;
        }

        $url = $this->baseUrl() . '/internal/docs/' . rawurlencode((string) $docId) . '/access';
        $options = array(
            'headers' => array(
                'Content-Type' => 'application/json',
                'X-Collab-Secret' => $this->secret(),
            ),
            'json' => array('reason' => $reason),
        );

        try {
            if (is_callable($this->httpClient)) {
                ($this->httpClient)($url, $options);
            } else {
                $client = $this->httpClient ?: new \GuzzleHttp\Client(array(
                    'timeout' => 2.0,
                    'connect_timeout' => 0.5,
                ));
                $client->post($url, $options);
            }
            return true;
        } catch (\Throwable $e) {
            if ($logger) {
                $status = method_exists($e, 'getResponse') && $e->getResponse() ? $e->getResponse()->getStatusCode() : 'none';
                $logger->error('Collab notify failed: doc=' . $docId . ' reason=' . $reason . ' status=' . $status);
            }
            return false;
        }
    }

    /**
     * The collab base URL without a trailing slash, or '' when switched off.
     *
     * @method baseUrl
     * @return string
     */
    protected function baseUrl()
    {
        return rtrim($this->setting('url'), '/');
    }

    /**
     * The shared secret sent as X-Collab-Secret.
     *
     * @method secret
     * @return string
     */
    protected function secret()
    {
        return $this->setting('secret');
    }

    /**
     * Reads a collab.* setting, falling back to the environment.
     *
     * @param  string $key url or secret.
     * @method setting
     * @return string
     */
    protected function setting($key)
    {
        global $settings;

        if ($settings && isset($settings->collab) && isset($settings->collab->$key) && $settings->collab->$key) {
            return (string) $settings->collab->$key;
        }

        return (string) (getenv('COLLAB_' . strtoupper($key)) ?: '');
    }
}
