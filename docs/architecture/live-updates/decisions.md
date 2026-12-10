# Live-updates decisions (Gaia)

Agreed publishing decisions for Gaia. Hermes routing and Prometheus handlers
are out of scope here.

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | Gaia → Hermes ingest after persist |
| Primary code | `app/api/v1/controllers/components/events/` |

---

## How to use this file

- Add a new decision whenever publishing behavior is agreed or changed.
- Record Gaia-owned choices only (what to emit, when, and how). Relay rooms
  and Ember screens belong in Hermes / Prometheus docs.
- Mark open questions separately so they are not treated as settled policy.

---

## Architecture decisions

### D-001 — Gaia publishes facts, never rooms

| | |
|---|---|
| Status | Accepted |
| Decision | After a successful persist, Gaia POSTs a domain-event envelope to Hermes. It does not name Socket.IO rooms, keep socket sessions, or target browsers. |
| Rationale | Persist and authorization stay in Gaia. Fan-out is Hermes. UI application is Prometheus. |
| Implications | Controllers and models call `HermesPublisher`. They never emit Socket.IO events. |

### D-002 — Ingest is fail-open

| | |
|---|---|
| Status | Accepted |
| Decision | Hermes HTTP failures, unknown event names, and missing project ids are logged and ignored. The REST (or model) save still succeeds. |
| Rationale | Live updates are a best-effort side effect. A down relay must not roll back or 500 a write the user already made. |
| Implications | `HermesPublisher` catches throwables. Missing required envelope fields return `null` without posting. |

### D-003 — Event names are an allowlist in Gaia

| | |
|---|---|
| Status | Superseded by D-013 (the allowlist now comes from the event registry) |
| Decision | Publishable names live in `EventNames`. `HermesPublisher` refuses anything outside the allowlist (originally a hand-kept list in `EventNames`, now `EventNames::allowed()`) before HTTP. |
| Rationale | Hermes will reject unknown names anyway. Failing locally keeps garbage off the wire and documents the contract in PHP. |
| Implications | Adding a live event requires `EventNames` plus the matching Hermes allowlist (`hermes/src/contract/names.js`). |

### D-004 — REST resources use controller components; notifications use a model hook

| | |
|---|---|
| Status | Accepted |
| Decision | Issue, milestone, conversation, comment, and vote live events attach via controller `$uses` (`Events\\…LiveEvents`). `notification.created` is invoked from `Systemnotificationrecipient::afterCreate`. |
| Rationale | Nested recipient rows are not created through REST, so a controller mixin never runs for them. |
| Implications | Do not reintroduce a generic model `afterCreate` live-sync for REST resources. Do not attach `NotificationLiveEvents` as a controller `$uses` mixin expecting recipient creates. |

### D-005 — Domain rules stay in components; HTTP/contract stay in `app/api/v1/controllers/components/events/support/`

| | |
|---|---|
| Status | Accepted |
| Decision | `EventNames`, `LiveEventEnvelope`, `HermesPublisher`, and `ProjectIdResolver` live under `app/api/v1/controllers/components/events/support/`. Each `*LiveEventsComponent` owns which fields and which event name fire for its resource. |
| Rationale | Envelope shape and ingest should not be copied per resource. Resource-specific “did status change?” logic should not live in the HTTP client. |
| Implications | New resources add a component (and `$uses`), not a new publisher class. |

### D-006 — User-scoped events reuse `projectId` as `user:<userId>`

| | |
|---|---|
| Status | Accepted |
| Decision | `notification.created` sets `projectId` to `user:` plus the recipient user id. There is no separate `scope` field on the envelope. |
| Rationale | Hermes already keys composite rooms on `(projectId, eventName)`. Reusing the field routes only to that recipient without a contract change. |
| Implications | Gaia must not put a real project id on notification envelopes. Replacing this with a dedicated `scope` field is a cross-repo contract change, not a Gaia-only fix. |

### D-007 — Comments and votes are live only on conversation rooms

| | |
|---|---|
| Status | Accepted |
| Decision | Comment and vote components publish only when `relatedTo` is `conversationroom` / `conversationrooms`. |
| Rationale | Issue comments, wiki comments, and similar threads are not subscribed by any Prometheus screen today. |
| Implications | `LiveEventsComponent::isConversationRelated()` is the shared gate. Issue/wiki comment live sync is out of scope until a client registers for it. |

### D-008 — Publish selective named events, not a generic “resource changed”

| | |
|---|---|
| Status | Accepted |
| Decision | Gaia emits specific names (`issue.status.changed`, `issue.assignee.changed`, …) with a `changes` payload for those fields. It does not emit a catch-all `resourceChanged`. |
| Rationale | Prometheus screens subscribe per event. A generic blob would force every open screen to interpret every write. |
| Implications | A new UI concern needs a new allowlisted name and a component branch, not a wider payload on an existing event. |

### D-009 — Machine ingest authenticates with the shared secret

| | |
|---|---|
| Status | Accepted |
| Decision | Gaia → Hermes `POST /publish` sends `X-Hermes-Secret` from `config/hermes.php` (`HERMES_SECRET`). This is not the user’s OAuth token. |
| Rationale | Ingest is a server-to-server call. Socket auth (user `GET /api/v1/user/me`) is a different door, owned by Hermes. |
| Implications | Do not send the current user’s access token as the publish credential. Do not treat removing query-string socket tokens as a reason to drop this header. |

### D-010 — Workflow agent runs are requested over the agent's user scope, with ids only

| | |
|---|---|
| Status | Accepted |
| Decision | A workflow's 'Run agent' step publishes `workflow.agent.run.requested` with `projectId` `user:<agentUserId>` (D-006), `resource` `{ type: 'workflowRun', id: <runId> }` and `meta` `workflowId`, `stepId`, `entityType`, `entityId`. `AgentRunLiveEvents` publishes it from the workflow engine, not from a controller component. Hermes D-017 is the other half. |
| Rationale | Only the agent's own runtime may receive the request. The prompt and the step's settings stay in Gaia: the runtime reads them from `GET /api/v1/workflowactorstep/{stepId}` with its own credentials, so nothing secret crosses the relay. |
| Implications | Never put the prompt, step inputs or credentials in this event. A runtime that misses the event (Hermes down, fail-open per D-002) still finds its pending steps through the REST resource, and an unclaimed step times out to the 'failed' output. |

### D-011 — Access changes are published to the affected user's scope, with the user id only

| | |
|---|---|
| Status | Accepted |
| Decision | Gaia publishes `user.access.changed` with `projectId` `user:<userId>` (D-006), `resource` `{ type: 'user', id: <userId> }` and no `changes` when a user's saved `accountStatus` changes (`UserController` fires `rest:afterAccessChange` after a deactivation's session revocation) and when a membership is created or deleted (`MembershipLiveEventsComponent`). Hermes D-009 scoping applies; the Hermes handler re-checks that user's sockets. |
| Rationale | Hermes checks a socket's access at connect and caches it, so a removed member or a disabled user would keep receiving events. Gaia owns access, so it tells Hermes when to re-check; Hermes asks Gaia for the new access rather than trusting a payload. |
| Implications | Role changes are out of scope (they don't change what Hermes routes). A missed event (Hermes down, fail-open per D-002) leaves the cached access until it expires. |

### D-012 — A delegable agent's run request also goes to the `runtimes` scope

| | |
|---|---|
| Status | Accepted |
| Decision | When the agent of a 'Run agent' step has non-empty delegation scopes (agents D-067), `AgentRunLiveEvents` publishes `workflow.agent.run.requested` a second time, with `projectId` `runtimes` and the same `resource` and `meta` as D-010. `RunAgentActor` marks the request `delegable`; the publisher does not read the agent. Hermes accepts the `runtimes` scope for this event only, and only runtime service sockets may listen on it. |
| Rationale | A runtime can then take run requests for every agent it may act for on one socket, instead of one socket per agent user. Only delegable agents qualify, because a runtime can act for an agent only through the delegation grant. |
| Implications | Several runtimes may hear the same request; the step's claim (`RunAgentActor` claim window) decides which one takes it. Non-delegable agents are still told only over `user:<agentUserId>`. Routing to a specific runtime is out of scope. Ids only, as in D-010. |

---

### D-013 — A file-based event registry decides which events Gaia raises and on which channels

| | |
|---|---|
| Status | Accepted |
| Decision | `app/metadata/events.php` records every domain event Gaia raises, keyed by name: description, `scopes` (one or more of `project`, `user`, `runtimes` and `service`; `serviceKind`, e.g. `ares` for `service:ares`, is required with `service` and allowed only then), the write that raises it (`source`, in `TriggerEventCatalog`'s shape), its channels (`hermes`, `workflow`), its consumers (documentation only), `enabled` and an optional `planned`. A planned entry is an event Hermes may already allow but Gaia does not raise yet: it has no `EventNames` constant, is not published on its channels and `HermesPublisher` treats it as not allowed. `EventRegistry` (`core/libs/events`) loads it with a plain `require` once per request and rejects unknown scopes and a missing or misplaced `serviceKind`. The registry replaces the hand-kept allowlist of D-003: `EventNames::isAllowed` and `EventNames::allowed()` answer from it (enabled and on `hermes`), and `HermesPublisher` drops, with a debug log, a known event that is disabled or not on `hermes` before any HTTP call. `EventNames` keeps its constants so code refers to events by name. |
| Rationale | Gaia raised events from two lists kept by hand (`EventNames` for Hermes, `TriggerEventCatalog` for workflows); one registry makes adding, removing or switching off an event one edit. A PHP file and not a database table: the registry is read on almost every API call, a `require` of a PHP array is served from opcache with no query, and changing it is a reviewed code change, like the model metadata next to it. |
| Implications | Hermes still has its own allowlist (`hermes/src/contract/names.js`) and checks it against the export (ah-4643): Gaia's enabled, non-planned `hermes` names must be in the allowlist; every allowlisted name must be in the registry on the `hermes` channel, planned included; the `user`, `runtimes` and `service` scope sets must match. A planned entry drops `planned` in the change that starts publishing it, and `check live-events` fails with "remove planned from <name>" when code emits a planned name. Turning `enabled` off needs a deploy, not an admin screen. An unknown name is still logged as an error. `TriggerEventCatalog` does not read the registry yet (a follow-up issue). gaia-dev's live-events scaffold writes the registry entry next to the `EventNames` constant, `check live-events` ties constants and hermes entries together, and `docs generate` exports the registry to `docs/generated/events.json` for Hermes' CI check; the hand-kept constants list in `EventNames` is gone. |

### D-014 — Chat-room events go to each participant's user scope, never to the project

| | |
|---|---|
| Status | Accepted |
| Decision | Direct and group threads (`Chatroom`, participants in `Converser`) publish `chatroom.created`, `chatroom.updated`, `chatroom.comment.created`, `chatroom.comment.updated` and `chatroom.comment.deleted` once per live participant, to `user:<userId>`, never to the project id. A person added to a room through `POST /converser` gets `chatroom.created` on their own scope only. Envelopes carry the room's `projectId` in `meta` so a client can ignore other projects. |
| Rationale | A chat room is readable by its participants only (agaia-5465); a project-scoped event would reach every project member's socket. New names keep them apart from the dual-scoped `conversation.*` events of discussion and vote rooms (D-007), which are unchanged. |
| Implications | `ChatroomScopedLiveEvents` reads the participants at publish time through `ThreadRecords::participantIds()`, so someone who left gets nothing more; a failed lookup publishes nothing (fail-open). The founders of a new room are added by `ThreadParticipantsComponent` without the Converser controller, so `ChatroomLiveEventsComponent` also sends `chatroom.created` to the founders taken from the model (`ThreadRoomRules::founders()`), whatever order the listeners run in. Hermes lists the names in `USER_SCOPED_EVENTS` (ah-5468). Leaving and deleting a room publish nothing yet. |

---

## Open questions

- Replace `projectId: "user:…"` with a real `scope` field (requires Hermes + Prometheus).
- Live events for issue comments, wiki, activity, or issue list/detail screens.
- Sharing the allowlist as a package instead of lockstep PHP / JS copies.
