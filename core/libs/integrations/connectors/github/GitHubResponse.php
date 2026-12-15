<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\GitHub;

/**
 * One GitHub REST API response as a plain value: its status, its decoded JSON body and the headers the connector
 * reads (Retry-After and the rate-limit headers), by lower-cased name.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\GitHub
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class GitHubResponse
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
     * GitHub's error message, or '' when the body has none.
     *
     * @return string
     */
    public function message(): string
    {
        return is_string($this->body['message'] ?? null) ? $this->body['message'] : '';
    }

    /**
     * Whether a 422 says the record already exists: a validation error coded already_exists (releases) or the
     * "Reference already exists" message (git refs).
     *
     * @return bool
     */
    public function saysAlreadyExists(): bool
    {
        if ($this->status !== 422) {
            return false;
        }
        foreach ((array) ($this->body['errors'] ?? []) as $error) {
            if (is_array($error) && ($error['code'] ?? null) === 'already_exists') {
                return true;
            }
        }

        return stripos($this->message(), 'already exists') !== false;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
