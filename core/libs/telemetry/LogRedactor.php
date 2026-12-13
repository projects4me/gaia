<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

/**
 * Masks secrets in the context of a log entry and truncates long strings.
 *
 * A value is masked when its key contains password, secret or token, or has a
 * word "key" (api_key, apiKey, KEY; not keyword or monkey), case-insensitive, or
 * when its key is a field that the model metadata marks secure. Arrays, plain
 * objects (stdClass) and JsonSerializable values are walked; other objects are
 * shown as [ClassName] so logging never runs domain code (no lazy loads).
 * Free text (messages, exception messages) has Bearer credentials and
 * name=value pairs with a sensitive name masked. Strings over 8 KB are truncated.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LogRedactor
{
    /**
     * What a masked value is replaced with.
     */
    const MASK = '[REDACTED]';

    /**
     * Strings longer than this many bytes are truncated.
     */
    const MAX_STRING_BYTES = 8192;

    /**
     * Appended to a truncated string.
     */
    const TRUNCATED = '…[truncated]';

    /**
     * Key fragments whose values are always masked (substring match).
     */
    const DENY_LIST = ['password', 'secret', 'token', 'passwd'];

    /**
     * Key words whose values are masked when they are a whole word of the key
     * (split on _, -, . and camelCase).
     */
    const DENY_WORDS = ['key', 'apikey', 'pwd'];

    /**
     * Secret shapes masked inside free text.
     */
    const TEXT_PATTERNS = [
        '/\\b(Bearer|Basic)\\s+[A-Za-z0-9._~+\\/=-]+/i' => '$1 ' . self::MASK,
        '/\\b([A-Za-z_]*(?:password|passwd|secret|token|api_?key)[A-Za-z_]*)(\\s*[=:]\\s*)("?)[^\\s"&,;]+/i' => '$1$2$3' . self::MASK,
    ];

    /**
     * How deep nested values are walked; deeper ones are replaced by a marker.
     */
    const MAX_DEPTH = 8;

    /**
     * @var SecureFieldCatalog
     */
    private $secureFields;

    /**
     * @param SecureFieldCatalog $secureFields the fields the model metadata marks secure
     */
    public function __construct(SecureFieldCatalog $secureFields)
    {
        $this->secureFields = $secureFields;
    }

    /**
     * The context with secrets masked and long strings truncated.
     *
     * @param array $context
     * @return array
     */
    public function redact(array $context): array
    {
        return $this->redactArray($context, 0);
    }

    /**
     * Whether the value under this key must be masked.
     *
     * @param string $key
     * @return bool
     */
    public function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        foreach (self::DENY_LIST as $fragment) {
            if (strpos($lower, $fragment) !== false) {
                return true;
            }
        }
        $words = preg_split('/[_\\-.\\s]+|(?<=[a-z0-9])(?=[A-Z])/', $key);
        foreach ($words as $word) {
            if (in_array(strtolower($word), self::DENY_WORDS, true)) {
                return true;
            }
        }
        return $this->secureFields->contains($key);
    }

    /**
     * Free text with Bearer/Basic credentials and sensitive name=value pairs
     * masked, then truncated.
     *
     * @param string $text
     * @return string
     */
    public function redactText(string $text): string
    {
        $masked = preg_replace(array_keys(self::TEXT_PATTERNS), array_values(self::TEXT_PATTERNS), $text);
        return $this->truncate($masked ?? $text);
    }

    /**
     * The string, cut to MAX_STRING_BYTES (on a UTF-8 boundary) when longer.
     *
     * @param string $value
     * @return string
     */
    public function truncate(string $value): string
    {
        if (strlen($value) <= self::MAX_STRING_BYTES) {
            return $value;
        }
        // mb_strcut drops a multibyte character split by the cut.
        return mb_strcut($value, 0, self::MAX_STRING_BYTES, 'UTF-8') . self::TRUNCATED;
    }

    /**
     * @param array $values
     * @param int $depth
     * @return array
     */
    private function redactArray(array $values, int $depth): array
    {
        $redacted = [];
        foreach ($values as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $redacted[$key] = self::MASK;
                continue;
            }
            $redacted[$key] = $this->redactValue($value, $depth + 1);
        }
        return $redacted;
    }

    /**
     * @param mixed $value
     * @param int $depth
     * @return mixed
     */
    private function redactValue($value, int $depth)
    {
        if (is_string($value)) {
            return $this->truncate($value);
        }
        if (is_scalar($value) || $value === null) {
            return $value;
        }
        if ($depth > self::MAX_DEPTH) {
            return '[max depth]';
        }
        if (is_array($value)) {
            return $this->redactArray($value, $depth);
        }
        if ($value instanceof \Throwable) {
            return $this->redactText(
                get_class($value) . ': ' . $value->getMessage() . ' at ' . basename($value->getFile()) . ':' . $value->getLine()
            );
        }
        if ($value instanceof \JsonSerializable) {
            $serialized = $value->jsonSerialize();
            return is_array($serialized)
                ? $this->redactArray($serialized, $depth)
                : $this->redactValue($serialized, $depth);
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_RFC3339_EXTENDED);
        }
        if ($value instanceof \stdClass) {
            return $this->redactArray(get_object_vars($value), $depth);
        }
        if (is_object($value)) {
            // No toArray()/__toString(): on a model these can run queries or lazy loads.
            return '[' . get_class($value) . ']';
        }
        // Resources and the like have no useful JSON form.
        return '[' . gettype($value) . ']';
    }
}
