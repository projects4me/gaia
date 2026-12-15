<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * Hides the credentials of connections in API documents: `credentials` becomes secret name => ['isSet' => bool]
 * (ConnectionCredentials::mask), and the stored hash of the webhook secret (`hookSecret`) is left out, so no secret,
 * ciphertext or hash leaves the server.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectionDocumentMasker
{
    /**
     * Mask every connection in a JSON:API document (data and included).
     *
     * @param array $document
     * @return array
     */
    public static function maskDocument(array $document): array
    {
        foreach (['data', 'included'] as $section) {
            if (empty($document[$section]) || !is_array($document[$section])) {
                continue;
            }
            if (isset($document[$section]['attributes'])) {
                $document[$section] = self::maskResource($document[$section]);
                continue;
            }
            foreach ($document[$section] as $index => $resource) {
                if (is_array($resource)) {
                    $document[$section][$index] = self::maskResource($resource);
                }
            }
        }

        return $document;
    }

    /**
     * Mask one connection resource; other resource types pass through unchanged.
     *
     * @param array $resource
     * @return array
     */
    public static function maskResource(array $resource): array
    {
        if (!isset($resource['type'], $resource['attributes']) || strtolower((string) $resource['type']) !== 'integrationconnection') {
            return $resource;
        }
        if (array_key_exists('credentials', $resource['attributes'])) {
            $resource['attributes']['credentials'] = ConnectionCredentials::mask($resource['attributes']['credentials']);
        }
        // Only the hash is stored; the plain secret is shown once, by the controller, when it is made.
        unset($resource['attributes']['hookSecret']);

        return $resource;
    }
}
