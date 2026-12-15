<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * An inbound webhook delivery as a plain value (Integrations D-001): its headers and its raw body, which a signature
 * is computed over. The webhook endpoint builds it from the HTTP request, so a connector never handles one.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class WebhookRequest
{
    /**
     * @var string[] Keyed by lower-cased header name
     */
    private array $headers = [];
    private string $body;

    /**
     * @param array $headers Header values by name (any case); a list value keeps its first entry
     * @param string $body The raw body
     */
    public function __construct(array $headers, string $body)
    {
        foreach ($headers as $name => $value) {
            if (is_array($value)) {
                if ($value === []) {
                    continue;
                }
                $value = reset($value);
            }
            $this->headers[strtolower((string) $name)] = (string) $value;
        }
        $this->body = $body;
    }

    /**
     * A header's value, by case-insensitive name, or null when absent.
     *
     * @param string $name
     * @return string|null
     */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function body(): string
    {
        return $this->body;
    }
}
