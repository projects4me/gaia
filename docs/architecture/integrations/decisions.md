# Integrations decisions (Gaia)

Agreed decisions for Gaia's integration platform: the connectors that talk to external systems, the connections that
configure them for a workspace, and the jobs, workflow nodes and webhooks that use them. The design is the Gaia doc
*Process Platform — Integration platform* (decisions PP-008, PP-009, PP-012, PP-014, PP-016, PP-017); this file
records what the code does.

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | The connector contract, the connector registry and connector error classification |
| Primary code | `core/libs/integrations/Connector.php`, `core/libs/integrations/ConnectorRegistry.php`, `core/libs/integrations/ConnectorError.php`, `core/libs/integrations/ConnectorDescription.php`, `core/libs/integrations/OperationDescriptor.php`, `core/libs/integrations/TriggerDescriptor.php`, `core/libs/integrations/ConnectorLimits.php`, `core/libs/integrations/ConnectorConnection.php`, `core/libs/integrations/ExecutionContext.php`, `core/libs/integrations/OperationResult.php`, `core/libs/integrations/WebhookRequest.php`, `core/libs/integrations/WebhookEvent.php`, `app/metadata/integrations.php`, `tests/libraries/integrations/FakeConnector.php` |

---

## How to use this file

- Add a new decision whenever integration behaviour is agreed or changed.
- Mark open questions separately so they are not treated as settled policy.

---

## Architecture decisions

### D-001 — Connectors implement one contract, are registered by key and version, and fail with the runtime's error classes

| | |
|---|---|
| Status | Accepted (agaia-5748) |
| Decision | **Contract.** A connector is a class implementing `Connector` (`core/libs/integrations/`), built with no constructor arguments: `describe()` returns a `ConnectorDescription` (key, name, version, auth types (at least one), `ConfigField`s with a secret flag, required scopes); `operations()` returns `OperationDescriptor`s (name, input and output JSON schemas, side-effect class `external_read` or `external_write` from `SideEffectClass`, so their steps run on the external lane, the business outcomes it declares such as `already_exists`, and whether it honours an idempotency key); `triggers()` returns `TriggerDescriptor`s (an inbound webhook event type and its payload schema); `limits()` returns `ConnectorLimits` (connect timeout 3 s and total 15 s by default, concurrency per connection 1 by default, and extra retryable 4xx statuses); `test(connection)` returns a `ConnectionTestResult` (credentials valid, missing scopes, a message; it passes only when both are right) without changing anything; `execute(operation, input, context)` returns an `OperationResult`; `verifyWebhook(request, connection)` returns whether the delivery is signed for the connection; `parseWebhook(request, connection)` returns a `WebhookEvent` (delivery id, event type, payload). A connector gets only plain values: `ConnectorConnection` (id, configuration, decrypted credentials, which it keeps out of `print_r`/`var_dump` and refuses to serialize), `ExecutionContext` (the connection, the idempotency key, the traceparent) and `WebhookRequest` (headers by case-insensitive name, raw body). **Registry.** `app/metadata/integrations.php` maps `key => [version => class]`; `ConnectorRegistry` reads it (`fromFile`), lists keys and versions (oldest first by `version_compare`), resolves `get(key, version)` (the newest version when none is given) once per version, and looks up `operation(key, version, name)` and `trigger(key, version, eventType)` (null for an undeclared type, which PP-009 acknowledges and drops). An unknown key, version or operation is a `ConnectorNotFound`; two versions of one key that `version_compare` finds equal (`1.0` and `1-0`) are refused when the registry is built; a class that is not a `Connector`, cannot be built without arguments, describes itself with another key or version, or declares an operation or trigger twice is refused with a logic error when first resolved. **Errors.** A connector fails with a `ConnectorError` of one of the runtime's classes (Runtime D-003): `retryable`, `rateLimited` (with Retry-After; a blank one makes it `retryable`), `nonRetryable` or `needsAttention`; `fromHttpStatus(status, message, retryAfter, limits)` classes a response as `JobError::fromHttpStatus` does, except that a status the connector lists in its limits' retryable statuses is retryable when it would otherwise not be (it never changes 401, 403 or 429); `toJobError()` returns the runtime's job error of the same class wrapping it, for the worker to hand to `JobQueue::fail`. A declared business outcome is not an error: it is `OperationResult::outcome(name, output)`, which a flow routes on and the runtime never retries. **Fake.** `tests/libraries/integrations/FakeConnector.php` (key `fake`, version 1; `tests/libraries/integrations/FakeConnectorV2.php` adds an operation) is driven by its input and makes no network calls, for the later issues' tests. |
| Why | PP-008: one class per external system (a PoEAA gateway) keeps that system's API, auth, limits and errors in one place, and the rest of the platform (connections, the execute job, the workflow node, the webhook endpoint) depends only on the contract. Passing plain values instead of models means a connector never reads or writes Gaia data; mapping and persistence stay with their own classes, which `tests/libraries/integrations/ConnectorContractTest.php` guards. Registering by version lets a connection pin the connector version it was set up with while a newer one ships beside it. Reusing the runtime's error classes means a connector failure is retried, rate limited or made dead exactly like any other job, with no second policy; the connector's own retryable statuses cover APIs that answer a temporary state with a 4xx. Keeping business outcomes out of errors lets a retried create that finds its record already made end as a result instead of failing. |
| Consequences | The registry is empty until the first real connector (GitHub, agaia-5758). Connectors take no constructor arguments, so the guarded HTTP client (a separate issue) reaches them through what `execute` is given or a later change to this decision. JSON schemas are carried, not yet validated. Pollable streams (`poll()`) and rate-limit windows (requests per window) are a later slice. |
