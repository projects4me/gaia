<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\ConnectionDocumentMasker;

/**
 * Masks the secrets of a JSON:API document that holds remote webhooks (Integrations D-016): each `integrationwebhook`
 * resource loses its handshakeSecret and has the secret in its callbackUrl replaced by CallbackUrl::MASK, and an
 * included connection is masked as its own controller masks it (ConnectionDocumentMasker).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RemoteWebhookDocumentMasker
{
    public const TYPE = 'integrationwebhook';

    /**
     * @param  array $document
     * @return array
     */
    public static function maskDocument(array $document): array
    {
        $document = ConnectionDocumentMasker::maskDocument($document);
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
     * @param  array $resource
     * @return array
     */
    public static function maskResource(array $resource): array
    {
        if (!isset($resource['type'], $resource['attributes']) || !is_array($resource['attributes'])
            || strtolower((string) $resource['type']) !== self::TYPE
        ) {
            return $resource;
        }
        unset($resource['attributes']['handshakeSecret']);
        if (array_key_exists('callbackUrl', $resource['attributes'])) {
            $resource['attributes']['callbackUrl'] = CallbackUrl::mask($resource['attributes']['callbackUrl']);
        }

        return $resource;
    }
}
