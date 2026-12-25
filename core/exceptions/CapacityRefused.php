<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Exception;

/**
 * A publish refused for the load the workflow would add (PP-018 §6.3, Workflows D-001): near the limit it is 409
 * Conflict (`capacityNearLimit`; publishing again with `confirmLoad: true` goes ahead), above the ceiling 422
 * Unprocessable Entity (`capacityExceeded`, with the estimate's advice). Either way the estimate is in the error's
 * `meta.capacity`, and nothing was written.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @category Exception
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityRefused extends Exception
{
    public const NEAR = 'capacityNearLimit';

    public const EXCEEDED = 'capacityExceeded';

    /**
     * @var string
     */
    private $error;

    /**
     * @var array
     */
    private $estimate;

    /**
     * @param string $message
     * @param int $code The HTTP status: 409 or 422
     * @param string $error NEAR or EXCEEDED
     * @param array $estimate The estimate (`CapacityEstimator::estimate`)
     */
    public function __construct(string $message, int $code, string $error, array $estimate)
    {
        parent::__construct($message, $code);
        $this->error = $error;
        $this->estimate = $estimate;
    }

    /**
     * A load at or above the warn percent, not confirmed.
     *
     * @param array $estimate
     * @return self
     */
    public static function near(array $estimate): self
    {
        return new self(
            'This workflow would bring the system near its capacity limit. Publish again with confirmLoad: true to go ahead.',
            409,
            self::NEAR,
            $estimate
        );
    }

    /**
     * A load above the ceiling.
     *
     * @param array $estimate
     * @return self
     */
    public static function exceeds(array $estimate): self
    {
        $advice = array_values(array_filter((array) ($estimate['advice'] ?? []), 'is_string'));

        return new self(
            trim('This workflow would take the system above its capacity ceiling, so it is not published. ' . implode(' ', $advice)),
            422,
            self::EXCEEDED,
            $estimate
        );
    }

    /**
     * @return string NEAR or EXCEEDED
     */
    public function getError(): string
    {
        return $this->error;
    }

    /**
     * @return array
     */
    public function getEstimate(): array
    {
        return $this->estimate;
    }

    /**
     * Build the http response without sending it.
     *
     * @param \Phalcon\Http\Response|null $response the response to build on; a new one when null
     * @return \Phalcon\Http\Response
     */
    public function toResponse(?\Phalcon\Http\Response $response = null): \Phalcon\Http\Response
    {
        $status = (int) $this->getCode();

        return ErrorResponse::build($status, $status === 409 ? 'Conflict' : 'Unprocessable Entity', [
            'error' => $this->error,
            'error_description' => $this->getMessage(),
            'meta' => ['capacity' => $this->estimate],
        ], [], $response);
    }
}
