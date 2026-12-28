<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * A connector's answer to a webhook handshake (WebhookHandshake, Integrations D-018): the HTTP status (2xx), the
 * headers and the body the endpoint sends as they are, and the secret to keep for the webhook, if the remote gave one.
 * It checks its own values, so a connector cannot make the endpoint send a header split across lines.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class HandshakeReply
{
    public const MAX_BODY = 4096;
    public const MAX_SECRET = 1024;

    private int $status;

    /**
     * @var string[] By header name
     */
    private array $headers = [];
    private string $body;
    private ?string $secret;

    /**
     * @param int $status 200 to 299
     * @param array $headers Header values by name
     * @param string $body At most MAX_BODY bytes
     * @param string|null $secret The secret to store for the webhook, 1 to MAX_SECRET bytes, or null
     * @throws \InvalidArgumentException When a value is not one the endpoint can send or store
     */
    public function __construct(int $status = 200, array $headers = [], string $body = '', ?string $secret = null)
    {
        if ($status < 200 || $status > 299) {
            throw new \InvalidArgumentException('A handshake reply has a 2xx status.');
        }
        foreach ($headers as $name => $value) {
            $name = (string) $name;
            if (!is_scalar($value) || preg_match('/\A[A-Za-z0-9!#$%&\'*+.^_`|~-]+\z/', $name) !== 1
                || preg_match('/[\x00-\x1F\x7F]/', (string) $value) === 1
            ) {
                throw new \InvalidArgumentException('A handshake reply header must be a token name with a one-line value.');
            }
            $this->headers[$name] = (string) $value;
        }
        if (strlen($body) > self::MAX_BODY) {
            throw new \InvalidArgumentException('A handshake reply body is at most ' . self::MAX_BODY . ' bytes.');
        }
        if ($secret !== null && ($secret === '' || strlen($secret) > self::MAX_SECRET)) {
            throw new \InvalidArgumentException('A handshake secret is 1 to ' . self::MAX_SECRET . ' bytes.');
        }
        $this->status = $status;
        $this->body = $body;
        $this->secret = $secret;
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * @return string[] By header name
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function body(): string
    {
        return $this->body;
    }

    /**
     * The secret to store for the webhook, or null when the handshake gave none.
     *
     * @return string|null
     */
    public function secret(): ?string
    {
        return $this->secret;
    }

    /**
     * Keeps the secret out of dumps and logs; the headers may echo it, so they are left out too.
     *
     * @return array
     */
    public function __debugInfo(): array
    {
        return [
            'status' => $this->status,
            'headers' => array_fill_keys(array_keys($this->headers), '***'),
            'secret' => $this->secret === null ? null : '***',
        ];
    }
}
