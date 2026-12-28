<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Integrations\Links\LinkSubject;
use Gaia\Libraries\Runtime\NonRetryableJobError;

/**
 * What an integration.execute job asks for (Integrations D-006): the connection, the operation, the input already
 * resolved by the caller, the idempotency key the connector sends with the call, the waiting step to resume with
 * the final result and the Gaia record whose link a creates or targets operation reads and writes (D-014). It is the
 * job's payload; a payload without a connection id or operation, with an input that is not an object, or with a link
 * subject that is not an entityType and localId, is refused as non-retryable, since no retry can fix it.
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
    private ?LinkSubject $subject;

    /**
     * @param string $connectionId
     * @param string $operation
     * @param array $input
     * @param string|null $idempotencyKey
     * @param string|null $stepId
     * @param LinkSubject|null $subject The Gaia record the call creates or targets a remote record for
     */
    public function __construct(
        string $connectionId,
        string $operation,
        array $input = [],
        ?string $idempotencyKey = null,
        ?string $stepId = null,
        ?LinkSubject $subject = null
    ) {
        if (trim($connectionId) === '' || trim($operation) === '') {
            throw new \InvalidArgumentException('A connector call needs a connection id and an operation.');
        }
        $this->connectionId = $connectionId;
        $this->operation = $operation;
        $this->input = $input;
        $this->idempotencyKey = $idempotencyKey === '' ? null : $idempotencyKey;
        $this->stepId = $stepId === '' ? null : $stepId;
        $this->subject = $subject;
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

        $subject = null;
        if (isset($payload['link'])) {
            $link = $payload['link'];
            $subject = is_array($link) ? LinkSubject::maybe($link['entityType'] ?? null, $link['localId'] ?? null) : null;
            if ($subject === null) {
                throw new NonRetryableJobError(
                    'The link of an ' . IntegrationExecuteJob::KIND . ' job needs an entityType and a localId.'
                );
            }
        }

        return new self(
            $text('connectionId'),
            $text('operation'),
            $input,
            $text('idempotencyKey'),
            $text('stepId'),
            $subject
        );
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
            'link' => $this->subject === null ? null : $this->subject->toArray(),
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

    /**
     * @return LinkSubject|null The Gaia record whose link the call reads and writes; null when it uses none
     */
    public function subject(): ?LinkSubject
    {
        return $this->subject;
    }
}
