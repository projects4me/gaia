<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

use Gaia\Libraries\Telemetry\LogRedactor;
use Gaia\Libraries\Telemetry\SecureFieldCatalog;

/**
 * The request a connector operation would send, masked so it can be shown and stored (Integrations D-010): method,
 * URL, headers and JSON body. The connection's own secret values are masked wherever they appear, sensitive header
 * names and body keys (LogRedactor's deny list) are masked whole, and Bearer/Basic credentials and secret name=value
 * pairs (LogRedactor::TEXT_PATTERNS) are masked in the URL, header values and body strings. Nothing is truncated, so
 * the preview keeps the full text a run sends. A body field whose name is on the deny list is masked even when it is
 * not a secret, and a very short secret value masks the same characters elsewhere in the request.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RequestPreview
{
    private string $method;
    private string $url;

    /**
     * @var array<string, string>
     */
    private array $headers;
    private ?array $body;

    /**
     * @param string $method The HTTP method, e.g. POST
     * @param string $url The absolute URL
     * @param array<string, string> $headers Header values by name
     * @param array|null $body The JSON body, decoded; null when the request has none
     * @param string[] $secrets The connection's secret values, plain, masked wherever they appear
     * @param LogRedactor|null $redactor
     */
    public function __construct(string $method, string $url, array $headers, ?array $body, array $secrets = [], ?LogRedactor $redactor = null)
    {
        $redactor = $redactor ?? new LogRedactor(new SecureFieldCatalog());
        $secrets = array_values(array_filter(array_map('strval', $secrets), function ($secret) {
            return $secret !== '';
        }));
        // Longest first, so a secret that contains another is masked whole.
        usort($secrets, function ($a, $b) {
            return strlen($b) <=> strlen($a);
        });
        $mask = function (string $text) use ($secrets): string {
            $masked = preg_replace(array_keys(LogRedactor::TEXT_PATTERNS), array_values(LogRedactor::TEXT_PATTERNS), str_replace($secrets, LogRedactor::MASK, $text));
            return $masked ?? LogRedactor::MASK;
        };

        $this->method = strtoupper($method);
        $this->url = $mask($url);
        $this->headers = [];
        foreach ($headers as $name => $value) {
            $name = (string) $name;
            $this->headers[$name] = $redactor->isSensitiveKey($name) ? LogRedactor::MASK : $mask((string) $value);
        }
        $this->body = $body === null ? null : self::maskBody($body, $mask, $redactor);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function url(): string
    {
        return $this->url;
    }

    /**
     * @return array<string, string> Masked header values by name
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * @return array|null The masked JSON body, or null when the request has none
     */
    public function body(): ?array
    {
        return $this->body;
    }

    /**
     * @return array {method, url, headers, body}
     */
    public function toArray(): array
    {
        return ['method' => $this->method, 'url' => $this->url, 'headers' => $this->headers, 'body' => $this->body];
    }

    private static function maskBody(array $values, callable $mask, LogRedactor $redactor): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && $redactor->isSensitiveKey($key)) {
                $values[$key] = LogRedactor::MASK;
            } elseif (is_string($value)) {
                $values[$key] = $mask($value);
            } elseif (is_array($value)) {
                $values[$key] = self::maskBody($value, $mask, $redactor);
            }
        }

        return $values;
    }
}
