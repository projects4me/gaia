<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Redmine;

/**
 * One Redmine REST API response as a plain value: its status, its decoded JSON body and the Retry-After header. A
 * success is a 2xx (an update answers 204 with no body); a failure carries `{"errors": ["...", ...]}`, which a 422
 * fills with the validation messages.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Redmine
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RedmineResponse
{
    private const MAX_MESSAGE = 500;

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
     * A member of the body as an array; [] when absent (e.g. `issue`, `issue_statuses`).
     */
    public function member(string $name): array
    {
        return is_array($this->body[$name] ?? null) ? $this->body[$name] : [];
    }

    /**
     * Redmine's error messages joined on one line and cut short; '' when none.
     */
    public function message(): string
    {
        $errors = $this->body['errors'] ?? [];
        $messages = [];
        foreach (is_array($errors) ? $errors : [$errors] as $error) {
            if (is_string($error)) {
                $messages[] = $error;
            }
        }
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags(implode('. ', $messages))));

        return mb_substr($text, 0, self::MAX_MESSAGE);
    }

    public function retryAfter(): ?string
    {
        return $this->retryAfter;
    }
}
