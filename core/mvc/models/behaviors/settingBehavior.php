<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Integrations\Execution\RuntimeKeyCaps;
use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitSettingValidator;
use Gaia\Libraries\Limits\SystemLimitValues;
use Gaia\Libraries\Utils\SettingsCipher;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * Write rules for application settings.
 *
 * - Secure values are encrypted before validation, so every later step
 *   (including auditBehavior) only ever sees ciphertext.
 * - An empty value on a secure setting keeps the stored one.
 * - name, groupName and secure are fixed once the row exists.
 * - A value of the group `limits` must be empty or a number of the limit's
 *   unit within its minimum and maximum (Limits D-001); a saved one is seen by
 *   this process's resolver at once.
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\MVC\Models\Behaviors
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class settingBehavior extends Behavior implements BehaviorInterface
{
    /**
     * Fields that cannot change after the setting is created.
     *
     * @var array
     */
    public const FIXED_FIELDS = ['name', 'groupName', 'secure'];

    /**
     * Cipher used for secure values; resolved from config when not injected.
     *
     * @var SettingsCipher|null
     */
    private $cipher;

    /**
     * Validator for the group `limits`; built from the configured catalog when not injected.
     *
     * @var LimitSettingValidator|null
     */
    private $limitValidator;

    /**
     * @param SettingsCipher|null        $cipher         Injected in tests; defaults to the configured key.
     * @param LimitSettingValidator|null $limitValidator Injected in tests; defaults to the configured catalog.
     */
    public function __construct(?SettingsCipher $cipher = null, ?LimitSettingValidator $limitValidator = null)
    {
        $this->cipher = $cipher;
        $this->limitValidator = $limitValidator;
    }

    /**
     * Returning false from a before* event cancels the save.
     *
     * @param  string         $eventType
     * @param  ModelInterface $model
     * @return mixed
     */
    public function notify($eventType, ModelInterface $model)
    {
        if (method_exists($this, $eventType)) {
            return $this->$eventType($model);
        }
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnCreate($model)
    {
        if (!$this->limitValueIsValid($model)) {
            return false;
        }

        if (!$this->isSecure($model) || $this->isEmpty($model->settingValue)) {
            return true;
        }

        return $this->encryptValue($model);
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        $original = $model->getSnapshotData();

        foreach (self::FIXED_FIELDS as $field) {
            if (isset($original[$field]) && (string) $model->$field !== (string) $original[$field]) {
                return $this->reject($model, "The setting {$field} cannot be changed.");
            }
        }

        if (!$this->limitValueIsValid($model)) {
            return false;
        }

        if (!$this->isSecure($model)) {
            return true;
        }

        $storedValue = isset($original['settingValue']) ? $original['settingValue'] : null;

        // Blank means "keep the current secret".
        if ($this->isEmpty($model->settingValue)) {
            $model->settingValue = $storedValue;
            return true;
        }

        // Unchanged ciphertext is fine; any other pre-encrypted value is not accepted from clients.
        if (SettingsCipher::isEncrypted($model->settingValue)) {
            return $model->settingValue === $storedValue
                ? true
                : $this->reject($model, 'Secure settings must be sent as plain text.');
        }

        return $this->encryptValue($model);
    }

    /**
     * The limits whose effective value the runtime keeps as a key cap (RuntimeKeyCaps).
     */
    private const CONCURRENCY_LIMITS = ['connection.concurrency', 'workspace.externalConcurrency'];

    /**
     * A saved limit is seen by this process's resolver at once, and a concurrency limit's key caps are rewritten.
     *
     * @param  ModelInterface $model
     * @return void
     */
    protected function afterSave($model)
    {
        if ($this->isLimit($model)) {
            SystemLimitValues::forget();
            if (in_array((string) $model->name, self::CONCURRENCY_LIMITS, true)) {
                RuntimeKeyCaps::onSharedConnection()->syncAll();
            }
        }
    }

    /**
     * Check the value of a `limits` setting; other groups pass.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    private function limitValueIsValid($model)
    {
        if (!$this->isLimit($model)) {
            return true;
        }

        if ($this->limitValidator === null) {
            $this->limitValidator = new LimitSettingValidator(LimitCatalog::fromConfig());
        }

        $problem = $this->limitValidator->problem((string) $model->name, $model->settingValue);

        return $problem === null ? true : $this->reject($model, $problem);
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    private function isLimit($model)
    {
        return (string) $model->groupName === SystemLimitValues::GROUP;
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    private function encryptValue($model)
    {
        $cipher = $this->getCipher();
        if (!$cipher->hasKey()) {
            return $this->reject($model, 'Secure settings cannot be saved: SETTINGS_ENCRYPTION_KEY is not configured.');
        }

        $model->settingValue = $cipher->encrypt($model->settingValue);
        return true;
    }

    /**
     * @return SettingsCipher
     */
    private function getCipher()
    {
        if ($this->cipher === null) {
            $this->cipher = SettingsCipher::fromConfig();
        }

        return $this->cipher;
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    private function isSecure($model)
    {
        return (int) $model->secure === 1;
    }

    /**
     * @param  mixed $value
     * @return bool
     */
    private function isEmpty($value)
    {
        return $value === null || $value === '';
    }

    /**
     * Add a validation message and cancel the save.
     *
     * @param  ModelInterface $model
     * @param  string         $message
     * @return bool
     */
    private function reject($model, $message)
    {
        $model->appendMessage(new Message($message, 'settingValue', 'InvalidValue'));
        return false;
    }
}
