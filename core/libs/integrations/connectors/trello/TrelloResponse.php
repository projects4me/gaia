<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Trello;

/**
 * One Trello REST API response as a plain value: its status, its decoded JSON body, the plain-text body of an error
 * (Trello answers most errors with a short text, such as "invalid token") and the Retry-After header.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Trello
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class TrelloResponse
{
    private const MAX_MESSAGE = 300;

    private int $status;
    private array $body;
    private string $text;
    private ?string $retryAfter;

    /**
     * @param int $status
     * @param array $body The decoded JSON body; [] when it was empty or not JSON
     * @param string $text The raw body of an answer that was not JSON
     * @param string|null $retryAfter The Retry-After header
     */
    public function __construct(int $status, array $body, string $text = '', ?string $retryAfter = null)
    {
        $this->status = $status;
        $this->body = $body;
        $this->text = $text;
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
     * Trello's error text, one line cut short: its plain-text answer, or the message of a JSON error; '' when none.
     */
    public function message(): string
    {
        $text = $this->text !== '' ? $this->text : (string) ($this->body['message'] ?? $this->body['error'] ?? '');
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($text)));

        return mb_substr($text, 0, self::MAX_MESSAGE);
    }

    public function retryAfter(): ?string
    {
        return $this->retryAfter;
    }
}
