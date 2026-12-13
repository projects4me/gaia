<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Gaia\Libraries\Telemetry\LogRedactor;
use Gaia\Libraries\Telemetry\SecureFieldCatalog;

/**
 * Masks secrets in the jobs and job attempts a response carries (Runtime D-008): in a job's payload the value of every
 * key on LogRedactor's deny list (key, password, secret, token), at any depth, and in a job's last error and an
 * attempt's error the secrets LogRedactor finds in free text. Long strings are cut as in the logs. Jobs and attempts
 * are found by their type among the response's resources and included resources, so an attempt included with its
 * job is masked too.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobRedactor
{
    /**
     * Per resource type (lower case): the JSON attributes, masked by key, and the text attributes, masked as text.
     */
    private const MASKED = [
        'job' => ['json' => ['payload'], 'text' => ['lastError']],
        'jobattempt' => ['json' => [], 'text' => ['error']],
    ];

    /**
     * @var LogRedactor
     */
    private $redactor;

    /**
     * @param LogRedactor|null $redactor The deny list's redactor by default
     */
    public function __construct(?LogRedactor $redactor = null)
    {
        $this->redactor = $redactor ?? new LogRedactor(new SecureFieldCatalog());
    }

    /**
     * The JSON:API document with the secrets of its jobs and attempts masked.
     *
     * @param  array $document
     * @return array
     */
    public function document(array $document): array
    {
        if (isset($document['data']) && is_array($document['data'])) {
            $document['data'] = isset($document['data']['type'])
                ? $this->resource($document['data'])
                : array_map([$this, 'resource'], $document['data']);
        }
        if (isset($document['included']) && is_array($document['included'])) {
            $document['included'] = array_map([$this, 'resource'], $document['included']);
        }

        return $document;
    }

    /**
     * One resource object, masked when it is a job or an attempt.
     *
     * @param  mixed $resource
     * @return mixed
     */
    private function resource($resource)
    {
        if (!is_array($resource) || !isset($resource['type'], $resource['attributes'])
            || !is_array($resource['attributes'])) {
            return $resource;
        }
        $type = strtolower((string) $resource['type']);
        if (!isset(self::MASKED[$type])) {
            return $resource;
        }
        foreach (self::MASKED[$type]['json'] as $name) {
            if (isset($resource['attributes'][$name]) && is_string($resource['attributes'][$name])) {
                $resource['attributes'][$name] = $this->json($resource['attributes'][$name]);
            }
        }
        foreach (self::MASKED[$type]['text'] as $name) {
            if (isset($resource['attributes'][$name]) && is_string($resource['attributes'][$name])) {
                $resource['attributes'][$name] = $this->redactor->redactText($resource['attributes'][$name]);
            }
        }

        return $resource;
    }

    /**
     * A JSON value with the values of its sensitive keys masked; text that is not a JSON object or list is masked
     * as free text.
     *
     * @param  string $json
     * @return string
     */
    private function json(string $json): string
    {
        $value = json_decode($json, true);
        if (!is_array($value)) {
            return $this->redactor->redactText($json);
        }
        if ($value === []) {
            // Nothing to mask, and re-encoding would turn {} into [].
            return $json;
        }

        return (string) json_encode($this->redactor->redact($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
