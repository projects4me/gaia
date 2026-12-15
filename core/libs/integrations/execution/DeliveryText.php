<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Telemetry\LogRedactor;
use Gaia\Libraries\Telemetry\SecureFieldCatalog;

/**
 * Makes a remote response body or an error message safe to keep on a delivery record (Integrations D-006): the
 * connection's own secret values are masked wherever they appear, a JSON body has its sensitive keys masked
 * (LogRedactor's deny list), free text has Bearer/Basic credentials and secret name=value pairs masked, and the result
 * is cut to MAX_BYTES on a UTF-8 boundary.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class DeliveryText
{
    /**
     * The most a kept excerpt or message may be, in bytes.
     */
    public const MAX_BYTES = 2048;

    public const TRUNCATED = '…[truncated]';

    private LogRedactor $redactor;

    /**
     * @var string[] The connection's secret values
     */
    private array $secrets;

    /**
     * @param string[] $secrets The connection's secret values, plain
     * @param LogRedactor|null $redactor
     */
    public function __construct(array $secrets, ?LogRedactor $redactor = null)
    {
        $plain = array_values(array_filter(array_map('strval', $secrets), function ($secret) {
            return $secret !== '';
        }));
        // A JSON body carries a secret escaped (a/b as a\/b, é as \u00e9): mask that spelling too.
        $escaped = [];
        foreach ($plain as $secret) {
            foreach ([0, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $flags) {
                $encoded = json_encode($secret, $flags);
                if (is_string($encoded)) {
                    $escaped[] = substr($encoded, 1, -1);
                }
            }
        }
        $this->secrets = array_values(array_unique(array_merge($plain, $escaped)));
        // Longest first, so a secret that contains another is masked whole.
        usort($this->secrets, function ($a, $b) {
            return strlen($b) <=> strlen($a);
        });
        $this->redactor = $redactor ?? new LogRedactor(new SecureFieldCatalog());
    }

    /**
     * @param string|null $text
     * @param int $maxBytes Where to cut the masked text, before the truncation mark
     * @return string|null Null for a null or empty text
     */
    public function mask(?string $text, int $maxBytes = self::MAX_BYTES): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }
        $text = str_replace($this->secrets, LogRedactor::MASK, $text);
        $json = json_decode($text, true);
        if (is_array($json) && $json !== []) {
            $text = (string) json_encode($this->redactor->redact($json), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $text = $this->redactor->redactText($text);
        if (strlen($text) <= $maxBytes) {
            return $text;
        }

        return mb_strcut($text, 0, $maxBytes, 'UTF-8') . self::TRUNCATED;
    }
}
