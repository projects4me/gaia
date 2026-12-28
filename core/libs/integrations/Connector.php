<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * Curated code for one external system (Integrations D-001; Process Platform — Integration platform, PP-008, 3.1).
 * Connections, the execute job, the workflow node and the webhook endpoint talk to an external system only through
 * this contract. A connector is a gateway (PoEAA): it knows the external API and nothing of Gaia, so it never reads or
 * writes Gaia models; it gets what it needs as plain values (ConnectorConnection, ExecutionContext, WebhookRequest,
 * WebhookContext).
 *
 * A connector is registered in app/metadata/integrations.php under its key and version, and is built with no
 * constructor arguments. Its failures are ConnectorErrors, which map onto the runtime's error classes (Runtime D-003);
 * a declared business outcome (such as already_exists) is a result, not an error.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface Connector
{
    /**
     * Key, name, version, auth types, configuration fields and required scopes.
     *
     * @return ConnectorDescription
     */
    public function describe(): ConnectorDescription;

    /**
     * The typed operations the connector performs, each name once.
     *
     * @return OperationDescriptor[]
     */
    public function operations(): array;

    /**
     * The inbound webhook event types the connector accepts, each type once.
     *
     * @return TriggerDescriptor[]
     */
    public function triggers(): array;

    /**
     * Timeouts, concurrency per connection and the extra HTTP statuses that are retryable.
     *
     * @return ConnectorLimits
     */
    public function limits(): ConnectorLimits;

    /**
     * Verify the connection's credentials and scopes without changing anything in the external system.
     *
     * @param ConnectorConnection $connection
     * @return ConnectionTestResult
     * @throws ConnectorError When the external system could not be asked (timeouts, 5xx, rate limits)
     */
    public function test(ConnectorConnection $connection): ConnectionTestResult;

    /**
     * Perform one of the connector's operations.
     *
     * @param string $operation An operation name from operations()
     * @param array $input Input matching the operation's input schema
     * @param ExecutionContext $context The connection, idempotency key and trace context of the call
     * @return OperationResult The output, or a declared business outcome
     * @throws ConnectorError When the call failed; its class decides retry (Runtime D-003)
     */
    public function execute(string $operation, array $input, ExecutionContext $context): OperationResult;

    /**
     * The request execute() would send for the same arguments, masked (Integrations D-010): built by the same code
     * execute() uses, with no network I/O and no token fetch, so a dry run can record a write or show a read without
     * calling the external system.
     *
     * @param string $operation An operation name from operations()
     * @param array $input Input matching the operation's input schema
     * @param ExecutionContext $context The connection, idempotency key and trace context of the call
     * @return RequestPreview
     * @throws ConnectorError Non-retryable when the operation is unknown or the input is not valid
     */
    public function preview(string $operation, array $input, ExecutionContext $context): RequestPreview;

    /**
     * Whether an inbound delivery carries the connector's valid signature for this connection. The context holds the
     * connection and its active registrations on the remote (callback URL, handshake secret; D-018).
     *
     * @param WebhookRequest $request
     * @param WebhookContext $context
     * @return bool
     */
    public function verifyWebhook(WebhookRequest $request, WebhookContext $context): bool;

    /**
     * Extract the event from a verified delivery. The event type may be one the connector does not declare; the
     * caller drops those (PP-009).
     *
     * @param WebhookRequest $request
     * @param ConnectorConnection $connection
     * @return WebhookEvent
     * @throws ConnectorError When the delivery cannot be read (non-retryable)
     */
    public function parseWebhook(WebhookRequest $request, ConnectorConnection $connection): WebhookEvent;
}
