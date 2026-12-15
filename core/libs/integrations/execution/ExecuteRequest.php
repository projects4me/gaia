<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Runtime\NonRetryableJobError;

/**
 * What an integration.execute job asks for (Integrations D-006): the connection, the operation, the input already
 * resolved by the caller, the idempotency key the connector sends with the call, and the waiting step to resume with
 * the final result. It is the job's payload; a payload without a connection id or operation, or with an input that
 * is not an object, is refused as non-retryable, since no retry can fix it.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ExecuteRequest
{
    private string $connectionId;
    private string $operation;
    private array $input;
    private ?string $idempotencyKey;
    private ?string $stepId;

    /**
     * @param string $connectionId
     * @param string $operation
     * @param array $input
     * @param string|null $idempotencyKey
     * @param string|null $stepId
     */
    public function __construct(
        string $connectionId,
        string $operation,
        array $input = [],
        ?string $idempotencyKey = null,
        ?string $stepId = null
    ) {
        if (trim($connectionId) === '' || trim($operation) === '') {
            throw new \InvalidArgumentException('A connector call needs a connection id and an operation.');
        }
        $this->connectionId = $connectionId;
        $this->operation = $operation;
        $this->input = $input;
        $this->idempotencyKey = $idempotencyKey === '' ? null : $idempotencyKey;
        $this->stepId = $stepId === '' ? null : $stepId;
    }

    /**
     * Read a job's payload.
     *
     * @param array $payload
     * @return ExecuteRequest
     * @throws NonRetryableJobError When the payload does not name a call
     */
    public static function fromPayload(array $payload): ExecuteRequest
    {
        $input = $payload['input'] ?? [];
        $text = function ($name) use ($payload) {
            $value = $payload[$name] ?? null;

            return is_string($value) && $value !== '' ? $value : null;
        };
        if ($text('connectionId') === null || $text('operation') === null || !is_array($input)) {
            throw new NonRetryableJobError(
                'An ' . IntegrationExecuteJob::KIND . ' job needs a connectionId, an operation and an object input.'
            );
        }

        return new self($text('connectionId'), $text('operation'), $input, $text('idempotencyKey'), $text('stepId'));
    }

    /**
     * @return array The job payload
     */
    public function toPayload(): array
    {
        return array_filter([
            'connectionId' => $this->connectionId,
            'operation' => $this->operation,
            'input' => (object) $this->input,
            'idempotencyKey' => $this->idempotencyKey,
            'stepId' => $this->stepId,
        ], function ($value) {
            return $value !== null;
        });
    }

    /**
     * @return string
     */
    public function connectionId(): string
    {
        return $this->connectionId;
    }

    /**
     * @return string
     */
    public function operation(): string
    {
        return $this->operation;
    }

    /**
     * @return array
     */
    public function input(): array
    {
        return $this->input;
    }

    /**
     * @return string|null
     */
    public function idempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }

    /**
     * @return string|null The waiting step to resume with the final result; null when no step waits
     */
    public function stepId(): ?string
    {
        return $this->stepId;
    }
}
