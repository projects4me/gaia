<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Monday;

/**
 * One monday.com GraphQL response as a plain value: its status, its decoded JSON body (`{"data": ...}`, with
 * `errors` for a failed query, which monday.com often answers with status 200; older failures are a flat
 * `error_message` and `error_code`) and the Retry-After header.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Monday
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class MondayResponse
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

    /**
     * A 2xx status and no GraphQL error: monday.com answers a failed query with 200 and an `errors` list.
     */
    public function isSuccess(): bool
    {
        return $this->status >= 200 && $this->status < 300 && $this->errors() === [];
    }

    public function body(): array
    {
        return $this->body;
    }

    /**
     * The `data` member; [] when absent.
     */
    public function data(): array
    {
        return is_array($this->body['data'] ?? null) ? $this->body['data'] : [];
    }

    /**
     * The errors, each as {message, code, retryIn}: the `errors` list, or the flat error_message of an older failure.
     *
     * @return array[]
     */
    public function errors(): array
    {
        $errors = [];
        foreach ((array) ($this->body['errors'] ?? []) as $error) {
            if (!is_array($error)) {
                continue;
            }
            $extensions = is_array($error['extensions'] ?? null) ? $error['extensions'] : [];
            $retryIn = $extensions['retry_in_seconds'] ?? null;
            $errors[] = [
                'message' => is_string($error['message'] ?? null) ? $error['message'] : '',
                'code' => is_string($extensions['code'] ?? null) ? $extensions['code'] : '',
                'retryIn' => is_numeric($retryIn) && $retryIn > 0 ? (string) (int) ceil((float) $retryIn) : null,
            ];
        }
        $raw = $this->body['errors'] ?? null;
        if ($errors === [] && $raw !== null && $raw !== [] && $raw !== '' && $raw !== false) {
            $errors[] = [
                'message' => is_string($raw) ? $raw : (is_array($raw) && is_string($raw['message'] ?? null) ? $raw['message'] : 'monday.com reported an error.'),
                'code' => '',
                'retryIn' => null,
            ];
        }
        if ($errors === [] && is_string($this->body['error_message'] ?? null)) {
            $errors[] = [
                'message' => $this->body['error_message'],
                'code' => is_string($this->body['error_code'] ?? null) ? $this->body['error_code'] : '',
                'retryIn' => null,
            ];
        }

        return $errors;
    }

    /**
     * The messages of the errors, joined on one line and cut short; '' when none.
     */
    public function message(): string
    {
        $messages = array_filter(array_column($this->errors(), 'message'), 'strlen');
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags(implode(' ', $messages))));

        return mb_substr($text, 0, self::MAX_MESSAGE);
    }

    public function retryAfter(): ?string
    {
        return $this->retryAfter;
    }
}
