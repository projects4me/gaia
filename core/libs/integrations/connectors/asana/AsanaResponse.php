<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Asana;

/**
 * One Asana REST API response as a plain value: its status, its decoded JSON body (`{"data": ...}`, or
 * `{"errors": [{"message": ...}]}` for a failure) and the Retry-After header.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Asana
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class AsanaResponse
{
    private const MAX_MESSAGE = 300;

    private int $status;
    private array $body;
    private ?string $retryAfter;

    /**
     * @param int $status
     * @param array $body The decoded JSON body; [] when it was empty or not JSON
     * @param string|null $retryAfter The Retry-After header
     */
    public function __construct(int $status, array $body, ?string $retryAfter = null)
    {
        $this->status = $status;
        $this->body = $body;
        $this->retryAfter = $retryAfter;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function isSuccess(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function body(): array
    {
        return $this->body;
    }

    /**
     * The `data` member: an object (a list for collections); [] when absent.
     */
    public function data(): array
    {
        return is_array($this->body['data'] ?? null) ? $this->body['data'] : [];
    }

    /**
     * The messages of Asana's `errors`, joined on one line and cut short; '' when none.
     */
    public function message(): string
    {
        $messages = [];
        foreach ((array) ($this->body['errors'] ?? []) as $error) {
            if (is_array($error) && is_string($error['message'] ?? null)) {
                $messages[] = $error['message'];
            }
        }
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags(implode(' ', $messages))));

        return mb_substr($text, 0, self::MAX_MESSAGE);
    }

    public function retryAfter(): ?string
    {
        return $this->retryAfter;
    }
}
