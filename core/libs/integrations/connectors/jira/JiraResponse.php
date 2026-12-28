<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Jira;

/**
 * One Jira REST API response as a plain value: its status, its decoded JSON body and the headers the connector reads
 * (Retry-After), by lower-cased name.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Jira
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class JiraResponse
{
    private int $status;
    private array $body;

    /**
     * @var string[]
     */
    private array $headers;

    /**
     * @param int $status
     * @param array $body The decoded JSON body; [] when it was empty
     * @param string[] $headers Header values by lower-cased name
     */
    public function __construct(int $status, array $body, array $headers = [])
    {
        $this->status = $status;
        $this->body = $body;
        $this->headers = array_change_key_case($headers, CASE_LOWER);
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
     * Jira's error text: its errorMessages, then each field error as "field: message"; '' when the body has none.
     *
     * @return string
     */
    public function message(): string
    {
        $parts = [];
        foreach ((array) ($this->body['errorMessages'] ?? []) as $message) {
            if (is_string($message) && $message !== '') {
                $parts[] = $message;
            }
        }
        foreach ((array) ($this->body['errors'] ?? []) as $field => $message) {
            if (is_string($message) && $message !== '') {
                $parts[] = "{$field}: {$message}";
            }
        }

        return implode(' ', $parts);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
