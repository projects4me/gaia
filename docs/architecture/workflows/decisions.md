# Workflows decisions (Gaia)

Agreed decisions for Gaia's workflow definitions: how a workflow's graph is published, versioned and pinned. The
design is the Gaia doc *Process Platform — Workflow and BPM engine* (decision PP-015, version pinning); this file
records what the code does.

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | The `workflow_versions` table and the `workflowversion` resource, publishing a workflow's draft, the workflow's `version`, the run's `workflowVersionId`, the backfill of versions for workflows activated before versions were stored, and runs executing from their pinned version |
| Primary code | `app/metadata/model/Workflowversion.php`, `core/mvc/models/behaviors/workflowversionBehavior.php`, `core/mvc/models/behaviors/workflowBehavior.php`, `core/libs/workflows/WorkflowPublisher.php`, `core/libs/workflows/WorkflowPublication.php`, `core/libs/workflows/WorkflowSnapshot.php`, `core/libs/workflows/WorkflowVersionBackfill.php`, `core/libs/runtime/StartupTask.php`, `app/api/v1/controllers/WorkflowversionController.php`, `app/api/v1/controllers/components/WorkflowPublishComponent.php`, `core/libs/workflows/WorkflowGraphSource.php`, `core/libs/workflows/WorkflowVersionGraph.php`, `core/libs/workflows/ActiveTriggerNodes.php`, `core/libs/workflows/RunRefusals.php` |

---

## How to use this file

- Add a new decision whenever workflow definition behaviour is agreed or changed.
- Mark open questions separately so they are not treated as settled policy.

---

## Architecture decisions

### D-001 — Publishing a workflow writes an immutable, numbered snapshot of its graph; runs are pinned to a version

| | |
|---|---|
| Status | Accepted (agaia-5694) |
| Decision | A `Workflowversion` (table `workflow_versions`: `workflowId`, `number`, `graph`, `graphHash`, `publishedBy`, `publishedAt`) is one published graph of a workflow, unique per (`workflowId`, `number`). The resource routes list, get and create only; `workflowversionBehavior` refuses any update. Reads are authorized by `workflow.get` and creates by `workflow.update` (permission map, RBAC D-075); no permission of its own needs granting. **Publish** is `POST /api/v1/workflowversion {workflowId}`: only `workflowId` is read from the body. `WorkflowPublisher::plan` reads the draft (the workflow's live nodes and edges), checks it with `WorkflowGraph::errors` and compares the hash of its snapshot with the latest version's. A draft that does not run, or that equals the latest version ("No changes since version N."), is refused with 422, and so is a workflow with no project. `plan` first takes a per-workflow advisory lock (`pg_advisory_xact_lock`, held to the end of the transaction), so concurrent publishes of one workflow plan one after the other and the second is refused as unchanged. Otherwise `WorkflowPublisher::stamp` fills the row with number = max(latest number, the workflow's current `version`) + 1, the graph, its hash, the current user and the time. `WorkflowPublishComponent` then makes the workflow Active and syncs its schedules, in the same transaction (`rest:afterCreateInTransaction`). **`PATCH /workflow status=Active`** goes through the same publisher (`workflowBehavior`): a draft that differs from the latest version becomes the next version, written by `WorkflowPublisher::record` after the update in its transaction; an unchanged draft activates the latest version again. `Workflow.version` is never written from a request: it is the activated version's number, and while the workflow is Active it follows its latest version. **Snapshot**: `{"nodes":[{"id","category","kind","name","config","positionX","positionY"}],"edges":[{"id","fromNodeId","fromPort","toNodeId"}]}`, ordered by id, config as an object, ids as in the draft. The hash (`WorkflowSnapshot::hash`) is SHA-256 of that JSON with object keys sorted and the positions left out. `Workflowrun.workflowVersionId` names the version a run is pinned to; `workflowVersion` keeps its number. **Backfill**: `WorkflowVersionBackfill`, a `StartupTask` that `php cli.php worker run` runs after the schedule sync, gives every Active workflow without a version a version of its current graph numbered with its current `version` (at least 1), and pins its `running` and `waiting` runs to it. Each workflow is done in its own transaction under the workflow's publish lock, so it is idempotent and safe for workers starting together; a failure is logged and the next start tries again. |
| Why | PP-015: a run must keep executing the graph it started with, so a published graph has to be stored, not only counted. Node and edge ids stay the draft's, so journal rows and actor steps keep pointing at the same node ids across versions. Keeping publish in one class used by both ways in avoids two definitions of "activate". The positions are left out of the hash because moving a node is allowed while a workflow is active and changes nothing a run does. Numbering above the stored `version` keeps numbers increasing for workflows counted before versions were stored. |
| Consequences | Runs execute from the snapshot and new runs record `workflowVersionId` since D-002 (agaia-5695). Editing an active workflow (drafts), migrating runs between versions and diffs are later work. A collection PATCH (`PATCH /workflow` with a `collection`) that activates a workflow writes its version outside that request's transaction. Prometheus reads the snapshot shape (aprom ui-versions), so changing it is a contract change. |

### D-002 — Runs start on the latest published version and take every step from its snapshot; disabling stops new runs only

| | |
|---|---|
| Status | Accepted (agaia-5695) |
| Decision | **Matching**: `ActiveTriggerNodes::ofKind` reads the trigger nodes of each Active workflow's latest version (highest `number`, one query with `DISTINCT ON`), not its draft nodes, and returns each with `versionId` and `versionNumber`. `EventRunStarter` writes them to the run (`EventRuns`: `workflowVersionId`, `workflowVersion`), so a run is pinned to the version its trigger node was matched in. The inline `WorkflowRunner` pins its run to `WorkflowVersionGraph::latest` and starts nothing for a workflow without a version. Schedule triggers (`WorkflowSchedules`, `ScheduleTriggerEvents`) read the same nodes, so a schedule is the published version's, and the publish paths' schedule sync (`WorkflowPublishComponent`, `WorkflowSchedulesComponent`) moves it to a new version's settings. **Executing**: `WorkflowWalk` reads a graph through `WorkflowGraphSource` (nodes and edges by a graph id). `WorkflowVersionGraph` (graph id = version id) decodes `Workflowversion.graph` and keeps the graphs it read in memory (versions are immutable; at most 32). `WorkflowStepJob`, `WorkflowResumeJob`, `StuckRunRecovery` and `WorkflowRunner` walk the run's `workflowVersionId` through it; `WorkflowGraphReader` (graph id = workflow id, the draft) stays the source for the editor checks, `WorkflowTestRun`, publishing, the backfill and `WorkflowReferenceSync`. The workflow row is still read for its name and acting user (`RunContext`). **Refusals** (`RunRefusals`): a run with no `workflowVersionId` fails at its next step job, resume or recovery with "The run is not pinned to a workflow version, so it has no graph to run.", and a run whose workflow was deleted with "The workflow no longer exists.". A workflow that is no longer Active does not stop a run in flight: disabling stops new runs only, and cancelling a run stays the admin's `workflowrun` PATCH (Runtime D-008). |
| Why | PP-015: a run that waits (an actor step) must resume on the graph it started with, whatever was published or disabled meanwhile, so all its journal rows belong to one version. Reading the trigger from the published version too keeps a run's first step and its later steps on the same graph and is what lets the draft be edited while a version is active (wf-drafts). Hiding the graph behind one interface keeps the walk the same for runs and test runs; only the source differs. |
| Consequences | No run-time path reads the live nodes or edges. `ScheduleTriggerEvents` still loads the trigger's `Workflownode` row as the outbox event's resource, so a schedule node deleted from the draft (editable while Active since agaia-5696) but still published disables its schedule at the next slot and raises nothing (it runs again after a republish). Moving runs to a newer version is not done. Every event decodes the latest version graph of each Active workflow once per match. |

## Open questions

Track unsettled policy here. Do not generate tests from these until accepted.

- None yet.

## Change log

| Date | Change |
|------|--------|
| 2026-12-14 | D-002 follow-up (agaia-5696): node and edge writes are allowed in every workflow status; runs read the pinned version, so the draft can change while Active |
| 2026-12-14 | D-002: runs are pinned to the latest published version at start and take their steps from its snapshot (`WorkflowGraphSource`, `WorkflowVersionGraph`, `ActiveTriggerNodes` on versions, `RunRefusals`); a disabled workflow no longer fails runs in flight |
| 2026-12-14 | D-001: `workflowversion` resource, publish through `WorkflowPublisher` (POST and PATCH status=Active), `Workflowrun.workflowVersionId`, and the version backfill at worker start (`StartupTask`) |
