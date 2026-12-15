<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * What a connector tells about the remote system's answer to one call, for the delivery record (Integrations D-006):
 * its HTTP status, the request id the remote system gave it, and its body. Each is optional: a connector that did not
 * reach the remote system, or whose API has no request id, leaves it out. The body is kept raw here; the delivery
 * recorder masks and caps it.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RemoteResponse
{
    private ?int $httpStatus;
    private ?string $requestId;
    private ?string $body;

    /**
     * @param int|null $httpStatus The remote system's HTTP status (100-599)
     * @param string|null $requestId The remote system's id of the request, e.g. GitHub's X-GitHub-Request-Id
     * @param string|null $body The response body, raw
     */
    public function __construct(?int $httpStatus = null, ?string $requestId = null, ?string $body = null)
    {
        if ($httpStatus !== null && ($httpStatus < 100 || $httpStatus > 599)) {
            throw new \InvalidArgumentException("HTTP status {$httpStatus} is not a status.");
        }
        $this->httpStatus = $httpStatus;
        $this->requestId = $requestId === null || trim($requestId) === '' ? null : trim($requestId);
        $this->body = $body;
    }

    /**
     * @return int|null
     */
    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }

    /**
     * @return string|null
     */
    public function requestId(): ?string
    {
        return $this->requestId;
    }

    /**
     * @return string|null
     */
    public function body(): ?string
    {
        return $this->body;
    }
}
