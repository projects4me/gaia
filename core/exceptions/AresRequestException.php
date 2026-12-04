<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Exception;

/**
 * Thrown when Ares does not accept a request Gaia hands to it. Ares either could not be reached in time or answered
 * 5xx (unavailable), or it answered and did not accept the request (refused: a 4xx or another unexpected status).
 * The message carries the cause, never the request's content.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @category Exception
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AresRequestException extends Exception
{
    /**
     * @var bool
     */
    private $refused;

    /**
     * @param string          $message
     * @param bool            $refused  true when Ares answered and did not accept the request
     * @param \Throwable|null $previous
     */
    public function __construct(string $message, bool $refused, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->refused = $refused;
    }

    /**
     * @return bool true when Ares answered and did not accept the request; false when it was unavailable
     */
    public function isRefused(): bool
    {
        return $this->refused;
    }
}
