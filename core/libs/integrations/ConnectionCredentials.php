<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

use Gaia\Libraries\Utils\SettingsCipher;

/**
 * The credentials of a connection (PP-014): a JSON object of secret field name to the value encrypted with
 * SettingsCipher, one ciphertext per secret. A write seals the submitted plain values and keeps the stored value of a
 * field left empty (as secure settings do); a ciphertext from a client is refused unless it is the stored one. What the
 * API returns is only which secrets are set, never a value.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectionCredentials
{
    public const NO_KEY = 'Credentials cannot be saved: SETTINGS_ENCRYPTION_KEY is not configured.';
    public const PLAIN_ONLY = 'Credentials must be sent as plain text.';

    private ?SettingsCipher $cipher;

    /**
     * @param SettingsCipher|null $cipher Injected in tests; the configured key when null
     */
    public function __construct(?SettingsCipher $cipher = null)
    {
        $this->cipher = $cipher;
    }

    /**
     * A credentials or config value as an array: an object, an array or its JSON text; null when it is none of them.
     * An empty value is an empty array.
     *
     * @param mixed $value
     * @return array|null
     */
    public static function decode($value): ?array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_object($value)) {
            $value = json_decode((string) json_encode($value), true);
        } elseif (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (!is_array($value) || ($value !== [] && array_keys($value) === range(0, count($value) - 1))) {
            return null;
        }

        return $value;
    }

    /**
     * Seal the submitted credentials over the stored ones.
     *
     * @param array $submitted Secret name => plain value; an empty or non-text value keeps the stored one
     * @param array $stored Secret name => ciphertext
     * @return array Secret name => ciphertext
     * @throws \InvalidArgumentException With a message for `credentials` when a value cannot be sealed
     */
    public function seal(array $submitted, array $stored): array
    {
        $sealed = $stored;
        foreach ($submitted as $name => $value) {
            if (!is_string($value) || $value === '') {
                continue;
            }
            if (SettingsCipher::isEncrypted($value)) {
                if (($stored[$name] ?? null) !== $value) {
                    throw new \InvalidArgumentException(self::PLAIN_ONLY);
                }
                continue;
            }
            $cipher = $this->cipher();
            if (!$cipher->hasKey()) {
                throw new \InvalidArgumentException(self::NO_KEY);
            }
            $sealed[(string) $name] = $cipher->encrypt($value);
        }

        return $sealed;
    }

    /**
     * Open the stored credentials for a connector call (Integrations D-006): each secret decrypted. Only the
     * integration.execute job does this, and the plain values go nowhere but the ConnectorConnection it builds.
     *
     * @param mixed $stored The stored credentials, as JSON text or decoded: secret name => ciphertext
     * @return array Secret name => plain value; an empty or non-text value is left out
     * @throws \RuntimeException When no key is configured, or a value is not ours or was tampered with
     */
    public function open($stored): array
    {
        $plain = [];
        foreach ((self::decode($stored) ?? []) as $name => $value) {
            if (!is_string($value) || $value === '') {
                continue;
            }
            $plain[(string) $name] = $this->cipher()->decrypt($value);
        }

        return $plain;
    }

    /**
     * What a client sees of stored credentials: each secret name with whether it is set.
     *
     * @param mixed $stored The stored credentials, as JSON text or decoded
     * @return array Secret name => ['isSet' => bool]
     */
    public static function mask($stored): array
    {
        $masked = [];
        foreach ((self::decode($stored) ?? []) as $name => $value) {
            $masked[(string) $name] = ['isSet' => is_string($value) && $value !== ''];
        }

        return $masked;
    }

    /**
     * @return SettingsCipher
     */
    private function cipher(): SettingsCipher
    {
        if ($this->cipher === null) {
            $this->cipher = SettingsCipher::fromConfig();
        }

        return $this->cipher;
    }
}
