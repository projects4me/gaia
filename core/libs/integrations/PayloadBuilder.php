<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * Builds the integration-facing payload of one resource (PP-016,
 * Integrations D-002): only the fields on its allowlist, plus the
 * `schemaVersion` of that list. A new model column never reaches an
 * integration until it is added here.
 *
 * Payloads only gain fields: a field is never taken off `FIELDS`; a field
 * the model no longer has moves to `RETIRED` and is sent as null.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
abstract class PayloadBuilder
{
    /**
     * The key of the payload's schema version.
     */
    public const SCHEMA_VERSION_KEY = 'schemaVersion';

    /**
     * The model the builder reads, e.g. `Milestone`.
     *
     * @return string
     */
    abstract public function resourceType(): string;

    /**
     * The version of the field list; raised when fields are added or retired.
     *
     * @return int
     */
    abstract public function schemaVersion(): int;

    /**
     * The allowlisted fields, sent with the record's value (null when absent).
     *
     * @return string[]
     */
    abstract public function fields(): array;

    /**
     * Fields that were once sent and no longer exist; always sent as null.
     *
     * @return string[]
     */
    public function retiredFields(): array
    {
        return [];
    }

    /**
     * The payload of a record: `schemaVersion`, then each allowlisted field.
     *
     * @param  array $record The record's values after the change.
     * @return array
     */
    public function build(array $record): array
    {
        $payload = [self::SCHEMA_VERSION_KEY => $this->schemaVersion()];
        foreach ($this->fields() as $field) {
            $payload[$field] = array_key_exists($field, $record) ? $record[$field] : null;
        }
        foreach ($this->retiredFields() as $field) {
            $payload[$field] = null;
        }

        return $payload;
    }

    /**
     * The changes of allowlisted fields only.
     *
     * @param  array $changes field => ['before' => ..., 'after' => ...]
     * @return array
     */
    public function changes(array $changes): array
    {
        return array_intersect_key($changes, array_flip($this->fields()));
    }
}
