<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Telemetry\LogRedactor;
use Gaia\Libraries\Telemetry\SecureFieldCatalog;

/**
 * The text a runtime reports with a block or an event, as it is stored (Agent runtime D-001): the signature trimmed
 * and cut to 255 characters with its SHA-256 hash, the reason trimmed and cut to 255 characters, the detail (a log
 * tail) with credentials masked and only its last 8 KB kept, and an event's note cut to 2,000 characters. Empty text
 * is stored as null.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentBlockText
{
    public const SIGNATURE_MAX_CHARS = 255;
    public const REASON_MAX_CHARS = 255;
    public const DETAIL_MAX_BYTES = 8192;
    public const NOTE_MAX_CHARS = 2000;

    /**
     * @var LogRedactor
     */
    private $redactor;

    /**
     * @param LogRedactor|null $redactor
     */
    public function __construct(?LogRedactor $redactor = null)
    {
        $this->redactor = $redactor ?? new LogRedactor(new SecureFieldCatalog());
    }

    /**
     * An id from the request, trimmed; '' when it is missing or not a single value (an array or object).
     *
     * @param  mixed $value
     * @return string
     */
    public function id($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * @param  mixed $value
     * @return string|null
     */
    public function signature($value): ?string
    {
        return $this->cut($value, self::SIGNATURE_MAX_CHARS);
    }

    /**
     * The hash repeats of a block are matched on (with the issue).
     *
     * @param  string $signature
     * @return string 64 hex characters
     */
    public function signatureHash(string $signature): string
    {
        return hash('sha256', $signature);
    }

    /**
     * @param  mixed $value
     * @return string|null
     */
    public function reason($value): ?string
    {
        return $this->cut($value, self::REASON_MAX_CHARS);
    }

    /**
     * The log tail with credentials masked, cut from the start so its last DETAIL_MAX_BYTES stay.
     *
     * @param  mixed $value
     * @return string|null
     */
    public function detail($value): ?string
    {
        if (!is_scalar($value) || trim((string) $value) === '') {
            return null;
        }
        $masked = $this->redactor->redactText($this->tail((string) $value));

        return $this->tail($masked);
    }

    /**
     * @param  mixed $value
     * @return string|null
     */
    public function note($value): ?string
    {
        return $this->cut($value, self::NOTE_MAX_CHARS);
    }

    /**
     * @param  mixed $value
     * @param  int   $maxChars
     * @return string|null
     */
    private function cut($value, int $maxChars): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : mb_substr($text, 0, $maxChars, 'UTF-8');
    }

    /**
     * The last DETAIL_MAX_BYTES of the text, on a UTF-8 boundary.
     *
     * @param  string $text
     * @return string
     */
    private function tail(string $text): string
    {
        $length = strlen($text);
        if ($length <= self::DETAIL_MAX_BYTES) {
            return $text;
        }
        // mb_strcut moves a start inside a character back to its first byte; skip that partial character instead.
        $start = $length - self::DETAIL_MAX_BYTES;
        while ($start < $length && (ord($text[$start]) & 0xC0) === 0x80) {
            $start++;
        }

        return substr($text, $start);
    }
}
