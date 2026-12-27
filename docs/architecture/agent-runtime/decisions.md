# Agent runtime decisions (Gaia)

Agreed decisions for what Gaia records about the agents a runtime runs: their blocks, retries, hand-offs and
resolutions, as data (Gaia doc *Process Platform — Agent runtime requirements*, AR-006).

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | Agent blocks and agent events reported by runtimes |
| Primary code | `app/metadata/model/Agentblock.php`, `app/metadata/model/Agentevent.php`, `app/models/Agentblock.php`, `core/mvc/models/behaviors/agentblockBehavior.php`, `core/mvc/models/behaviors/agenteventBehavior.php`, `core/libs/agents/blocks/AgentBlockLifecycle.php`, `core/libs/agents/blocks/AgentBlockRepeats.php`, `core/libs/agents/blocks/AgentBlockText.php`, `core/libs/agents/blocks/AgentEvents.php`, `core/libs/agents/RuntimeAgents.php` |

---

## How to use this file

- Add a new decision whenever what Gaia records about an agent's work, or who may write it, is agreed or changed.
- Mark open questions separately so they are not treated as settled policy.

---

## Architecture decisions

### D-001 — Blocks, retries, hand-offs and resolutions are data: Agentblock and Agentevent

| | |
|---|---|
| Status | Accepted (agaia-5880, AR-006) |
| Decision | **Agentblock** (`agent_blocks`): `issueId`, `projectId`, `agentId`, `step` (implement, ci_fix, conflict_fix, review_fix, other), `class` (contention, service_down, broken, other; null until classified), `signature` (at most 255 characters) and `signatureHash` (its SHA-256), `reason` (at most 255 characters), `detail` (the log tail with credentials masked by `LogRedactor::redactText`, its last 8 KB kept), `status` (open, retry_due, retrying, escalated, resolved), `retryCount`, `firstBlockedAt`, `lastBlockedAt`, `nextRetryAt`, `resolvedAt`, `resolution` (retried_ok, fixed_by_issue, person, cancelled), `resolvedByIssueId`, `blockerIssueId`; indexes (issueId, status) and (signatureHash, firstBlockedAt). **Agentevent** (`agent_events`): `issueId`, `projectId`, `agentId`, `blockId` (null for a hand-off without a block), `kind` (blocked, retried, handed_off, escalated, resolved), `at`, `note` (at most 2,000 characters); `projectId` is added to the issue's list so members' reads are scoped by project like the block's. Both record the reporting runtime's oauth client id in the system field `serviceClientId` (`ServiceAcl::stampCreate`, Rbac D-076). **Report.** `POST /agentblock` by a runtime, with issueId, agentId, step, signature and optionally reason, detail and blockerIssueId, for an agent it serves (`RuntimeAgents::serves`: the agent's own runtime, else its workspace's, Rbac D-073, D-080) on a live issue; `agentblockBehavior` derives projectId from the issue, the hash, status open, retryCount 0 and both block times, and refuses (422) an unknown step, a missing signature, an unknown issue or blocker issue, an agent the runtime does not serve, or a create without a runtime. **Repeat.** `Agentblock::save` holds a transaction-scoped advisory lock on issue and hash (`AgentBlockRepeats::lockAndFindOpen`); when a live block on the issue with that hash is not resolved, it updates that block's `lastBlockedAt` (and its reason, detail and blocker when reported) and adds a `blocked` event instead of inserting; the response is that block. A report after the block was resolved opens a new block. **Moves.** `PATCH /agentblock/{id}` by the runtime may change status, nextRetryAt, resolution, resolvedByIssueId, reason, detail and blockerIssueId; the fields that identify the block (issue, project, agent, step, signature, hash, firstBlockedAt) are refused. A change is checked against the stored row read `FOR UPDATE` in the save's transaction (`AgentBlockReferences::lockedState`), and the repeat reads the open block `FOR UPDATE` too, so concurrent changes and repeats apply one after the other; retryCount always follows the stored value; nextRetryAt must be a date and time. `AgentBlockLifecycle::canMove`: any status that is not resolved may move to any other, resolved is final (no field of a resolved block may change); resolving needs a resolution, and `fixed_by_issue` a live resolving issue, and stamps resolvedAt; only a resolved block has a resolution; moving to retrying adds one to retryCount. Each move writes its event in the save's transaction (`AgentBlockLifecycle::eventKind`): open `blocked`, retrying `retried`, escalated `escalated`, resolved `resolved` (note: the resolution); retry_due only schedules and writes none. The report writes `blocked` (note: the reason). **Hand-off.** `POST /agentevent` by a runtime accepts only kind `handed_off`, for an agent it serves on a live issue, with an optional `blockId` of a block of the same issue; events are never changed. **Reads.** One request answers "why was this issue blocked, for how long and what unblocked it": `GET /agentblock?query=((Agentblock.issueId : X))&rels=events`. **ACL.** `acl.users` is `['get']` on both: users and agents only read (a list in `acl.users` names the actions users may perform; `false` still closes the resource, Rbac D-077), with `issue.get` (permission map, Rbac D-075) in the block's project (group Project). The service kind `runtime` reads, creates and updates blocks and reads and creates events, filtered to the agents it serves; the kind `observability` reads both. The runtime kind's default scopes add `agentblock.get`, `agentblock.create`, `agentblock.update`, `agentevent.get` and `agentevent.create`; the observability kind's add `agentblock.get` and `agentevent.get`. No DELETE route. |
| Why | Talos wrote blocks only as comment text, so how long an issue was blocked, how often a failure recurred and what unblocked it could not be counted (AR-006). Matching a repeat on the issue and the signature hash keeps one row per block, so counts and durations stay honest; the lock keeps two reports of the same block at once from making two rows. Writing the event in the save's transaction keeps the story and the state from drifting apart. Users only reading keeps the record the runtime's account of what happened. |
| Consequences | New tables `agent_blocks` and `agent_events` (from the model metadata). Existing runtime and observability clients keep their stored scopes: an admin adds the new ones to each. Classifying a block and normalising its signature are agaia-5881; retries and Prometheus UI are out of scope; the Agents dashboard panels are agaia-5887. |

---

## Changelog

| Date | Change |
|---|---|
| 2026-12-27 | D-001: Agentblock and Agentevent record agent blocks and events; `acl.users` may list the actions users may perform (agaia-5880) |
