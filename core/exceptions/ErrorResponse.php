<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Exception;

use Phalcon\Http\Response;

/**
 * Builds the HTTP error response for a Gaia exception without sending it.
 *
 * The status, the optional JSON body and any extra headers are written onto the
 * given response, or onto a new one, so a caller can either send it (a normal
 * request) or keep it as one result among many (a bulk request).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @category Exception
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ErrorResponse
{
    /**
     * @param int $status HTTP status code
     * @param string $reason HTTP reason phrase
     * @param array|null $body JSON body; null leaves the content untouched
     * @param array $headers extra headers, name => value
     * @param Response|null $response the response to build on; a new one when null
     * @return Response
     */
    public static function build(
        int $status,
        string $reason,
        ?array $body = null,
        array $headers = [],
        ?Response $response = null
    ): Response {
        $response = $response ?? new Response();
        $response->setStatusCode($status, $reason);
        foreach ($headers as $name => $value) {
            $response->setHeader($name, $value);
        }
        if ($body !== null) {
            $response->setJsonContent($body);
        }
        return $response;
    }

    /**
     * Add the request's correlation id to a JSON error body, so a person can
     * quote it and the logs and traces of the request can be found.
     *
     * A response without a JSON object body, or a null id, is left as it is.
     *
     * @param Response $response a built error response
     * @param string|null $correlationId the trace id; null adds nothing
     * @return Response
     */
    public static function withCorrelationId(Response $response, ?string $correlationId): Response
    {
        if ($correlationId === null) {
            return $response;
        }
        // Decode as objects so nested empty objects stay objects when re-encoded.
        $body = json_decode((string) $response->getContent(), false, 512, JSON_BIGINT_AS_STRING);
        if (!is_object($body)) {
            return $response;
        }
        $body->correlationId = $correlationId;
        $response->setJsonContent($body);
        return $response;
    }
}
