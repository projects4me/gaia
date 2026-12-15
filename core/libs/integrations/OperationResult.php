<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * What a successful execute() returns (Integrations D-001): the operation's output, or a business outcome it declares
 * (such as already_exists) with any output that goes with it. A business outcome is a named result the flow can route
 * on, not an error, so the runtime never retries it. withResponse() adds what the remote system answered, for the
 * delivery record (Integrations D-006).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class OperationResult
{
    private ?string $outcome;
    private array $output;
    private ?RemoteResponse $response = null;

    private function __construct(?string $outcome, array $output)
    {
        $this->outcome = $outcome;
        $this->output = $output;
    }

    /**
     * The operation did what it was asked.
     *
     * @param array $output Matching the operation's output schema
     * @return OperationResult
     */
    public static function success(array $output): OperationResult
    {
        return new self(null, $output);
    }

    /**
     * The operation ended in one of its declared business outcomes.
     *
     * @param string $outcome e.g. already_exists
     * @param array $output e.g. the existing record's id
     * @return OperationResult
     * @throws \InvalidArgumentException When the outcome is not a valid name
     */
    public static function outcome(string $outcome, array $output = []): OperationResult
    {
        if (!preg_match(OperationDescriptor::NAME_PATTERN, $outcome)) {
            throw new \InvalidArgumentException('Invalid business outcome ' . var_export($outcome, true) . '.');
        }

        return new self($outcome, $output);
    }

    public function isBusinessOutcome(): bool
    {
        return $this->outcome !== null;
    }

    /**
     * @return string|null The business outcome, null on success
     */
    public function businessOutcome(): ?string
    {
        return $this->outcome;
    }

    public function output(): array
    {
        return $this->output;
    }

    /**
     * The same result with what the remote system answered.
     *
     * @param RemoteResponse $response
     * @return OperationResult
     */
    public function withResponse(RemoteResponse $response): OperationResult
    {
        $result = clone $this;
        $result->response = $response;

        return $result;
    }

    /**
     * What the remote system answered, when the connector told it.
     *
     * @return RemoteResponse|null
     */
    public function response(): ?RemoteResponse
    {
        return $this->response;
    }
}
