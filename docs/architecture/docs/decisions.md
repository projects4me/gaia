# Docs Decisions

Agreed decisions for the Docs module in Gaia. Add a new decision whenever behavior is agreed or changed.

| Field | Value |
|-------|-------|
| Status | In progress |
| Scope | Gaia backend, `Doc` resource |
| Primary code | `app/metadata/model/Doc.php`, `app/api/v1/controllers/DocController.php`, `core/mvc/models/behaviors/docBehavior.php`, `core/mvc/models/behaviors/doccontentBehavior.php` |

---

## Architecture decisions

### D-001 — Docs is independent of Wiki

| | |
|---|---|
| Status | Accepted; consequence settled by D-009 (Wiki is dropped, nothing is migrated) |
| Decision | Docs is a new, independent module built from scratch. It shares no code or tables with Wiki, beyond the generic Tag/Tagged tagging. |
| Rationale | Wiki is kept unchanged while Docs is built, so neither module constrains the other. |
| Consequence | Once the Docs module is complete, the Wiki code is retired. Whether existing wiki content is migrated into Docs or dropped is decided at retirement, once the Docs body format is settled. |

### D-002 — The Yjs state in Doccontent is the master copy

| | |
|---|---|
| Status | Accepted |
| Decision | A doc's content lives in its own resource, `Doccontent`. The Yjs state is the master copy. `html` and `plainText` are derived copies for export, search and AI, written by the collab server and never edited directly. The state is base64 in a text column because the REST API is JSON. |
| Rationale | Autosaves are frequent and large. Keeping them off the `Doc` row means they do not rewrite the doc metadata, are not copied into the audit log (`Doccontent` has no `auditBehavior`) and never travel with list queries of docs. |
| Consequence | `Doc` has no body field. Anything that needs the text reads the derived copies, and a change to the state is followed by a rewrite of both. |

### D-003 — Content is written with the connected user's own token

| | |
|---|---|
| Status | Accepted |
| Decision | The collab server saves content with the token of the user who is connected, not with a service account. |
| Rationale | Gaia ACL (`doccontent.*` through the project group) and `modifiedUser` stay authoritative, so the content has the same access rules and audit trail as any other resource. |
| Consequence | A user without `doccontent.update` cannot change content through the collab server either. |

### D-004 — One merged snapshot row per doc, no update log

| | |
|---|---|
| Status | Accepted |
| Decision | A doc has one `Doccontent` row holding the merged Yjs state. Gaia enforces this: a second row for the same `docId` fails validation, and the unique index on `docId` backs it up against concurrent creates. A deleted row still counts, so a doc whose row was deleted cannot get a second one; restoring a deleted row is not part of this resource yet. |
| Rationale | An update log grows without bound and needs compaction. Version history is out of scope for now. |
| Consequence | Version history, if wanted, is a separate resource later. |

### D-005 — A locked doc's content is read-only; only its owner or a project admin changes the lock

| | |
|---|---|
| Status | Accepted |
| Decision | While `Doc.locked` is true, its `Doccontent` row cannot be created or changed (`doccontentBehavior` fails validation, 422) or deleted (its `beforeDelete` cancels the delete before the soft delete runs, 409). Only the doc's stored `ownerId`, or a user whose ACL allows `project.update` (the project admin capability, as in RBAC D-052 privilege is a grant, not a role name), may change `locked`; `docBehavior` fails validation (422) for anyone else. The same rule guards a change of `ownerId`, and the owner is read from the stored row, so an editor cannot make itself the owner and then change the lock. Every other doc write still needs `doc.update`, and content writes `doccontent.update`, like any resource. |
| Rationale | Gaia owns authorization (D-003), so the collab server and the UI cannot be trusted to honor the lock. A validation rule in the model's behaviour holds for every write path, not only REST. |
| Consequence | Outside a request (no ACL loaded, e.g. a workflow) only the owner may change the lock. Under the permissive resolution mode (RBAC D-011) a role with no row for `doc.update` or `doccontent.update` is allowed, so a role meant to only read or create docs needs explicit deny rows. |

### D-006 — Version history is a separate Docversion resource

| | |
|---|---|
| Status | Proposed |
| Decision | A doc's version history lives in its own resource, Docversion. Each version is a full snapshot of the Yjs state, with a kind (auto, named, checkpoint or restore), its author and an optional name. Older versions are thinned over time, so auto versions grow sparser with age while named versions are kept (retention policy: D-010). `Doccontent` stays one merged state. |
| Rationale | Full snapshots restore without replaying anything, and keeping them in their own resource leaves `Doccontent` small and the merged state the single master copy (D-002). |
| Consequence | D-004 is unchanged: Docversion is the "separate resource later" it names. Restoring a version writes its state back into `Doccontent` and records a version of kind restore; like any content write, a restore is refused while the doc is locked (D-005). |

### D-007 — AI changes enter a doc only through the doc server

| | |
|---|---|
| Status | Proposed; narrowed to AI suggestions by D-017 (an API client's own content write is not one) |
| Decision | Agents never write `Doccontent`, its `html` or its `plainText` directly. They send intents to the doc server, which applies them to the doc as suggestions or notes that a person accepts or rejects (Hermes D-027). |
| Rationale | The doc server holds the live Yjs state, so only it can merge an AI change with what people are typing at the same moment. Making every AI change a suggestion keeps a person in charge of what the doc says. |
| Consequence | No agent or service needs write access to `Doccontent`. An accepted suggestion is saved like any other edit, with the accepting user's token (D-003) and under the doc lock (D-005). |

### D-008 — Docassist is a request log and budget

| | |
|---|---|
| Status | Proposed |
| Decision | Docassist records each AI run on a doc. For a person's ask or review, Gaia checks access, rate and budget, records who the agent acted for, forwards the request to Ares and answers 202. Clio logs its own proactive runs (D-014). Each row records the doc's AI mode at the time (`aiMode`). The result arrives in the doc live, through the doc server (D-007). Docassist never returns content for the browser to apply. |
| Rationale | Gaia owns authorization and accounting, so the request is checked and logged there. Returning content to the browser would give the AI a second write path that bypasses the doc server. |
| Consequence | The browser shows a pending request until the suggestion appears in the doc. The log gives the rate and budget checks their counts and keeps an audit trail of who asked for what. Ares taking the request moves the row to sent; Ares unavailable or refusing it moves the row to failed (ares_unavailable, ares_refused) and the create answers 502, never success. |

### D-009 — Wiki is dropped

| | |
|---|---|
| Status | Proposed |
| Decision | Wiki is retired without migrating its content into Docs. |
| Rationale | A migration would need a converter from wiki markup to the Yjs state (D-002). Dropping the content keeps the retirement a clean removal. |
| Consequence | This settles the open question in D-001's consequence; D-001's decision text is left as written, and only its Status points here. The Wiki code and tables are removed when Docs is complete. |

### D-010 — Version retention thins old versions with a hard delete

| | |
|---|---|
| Status | Proposed |
| Decision | The `docs.reconcile` schedule thins each doc's versions, with ages from `dateCreated` in UTC. Named and restore versions are always kept. Auto and checkpoint versions under 24 hours are all kept; from 24 hours to 7 days one per clock hour is kept; from 7 to 90 days one per day; over 90 days one per ISO week. In each bucket the latest is kept, auto and checkpoint together. Docversionstate rows no Docversion points at and older than 1 hour (the second create failed) are removed too. Thinned versions and their states are hard-deleted, in batches of 500 versions, one transaction per batch. A version a restore points at is also kept. |
| Rationale | Version history must not grow without bound, and the goal of thinning is to reclaim space, which a soft delete would not do. The selection is a pure function of a doc's versions and the time, and repeating it finds nothing more, so the handler needs no stored progress and stops at the deadline. |
| Consequence | This is a deliberate exception to Gaia's soft-delete rule, limited to Docversion and Docversionstate rows. A removed version cannot be restored. |

### D-011 — A Docassist request over a project limit is saved as rejected and answered 429

| | |
|---|---|
| Status | Proposed |
| Decision | A Docassist create checks the project's Projectai limits in the order user_rate, project_rate, user_budget, project_budget; an empty limit is skipped and a limit is hit when the usage has reached it. A rate counts the requests of the rolling last hour, rejected ones not counted; a budget sums `costUsd` of the current calendar month in UTC. A request over a limit is still saved, with status `rejected` and the limit's code as `reason`, and the create answers 429 naming the reason, the limit and the Docassist id; it is never forwarded to Ares. Access refusals (no edit permission, a locked doc, AI off) stay plain errors with no row. The check lives in `DocassistLimits`, called from `docassistBehavior`; `DocassistController` only turns the rejected row into the 429. The count and the insert run in one transaction under a per-project advisory lock (`pg_advisory_xact_lock`), taken in `DocassistUsage`. |
| Rationale | Saving refused requests keeps usage and abuse in one log. Not counting rejected rows for a rate means retries while blocked do not extend the block. The lock stops two requests at once from both taking the last free slot. |
| Consequence | A budget is soft by the requests in flight: their cost is only known when they finish, so requests accepted under the budget can together end up over it. A limit of 0 refuses every request. |

### D-012 — A Docassist ask may carry the person's selection as blockIds

| | |
|---|---|
| Status | Proposed |
| Decision | `Docassist.blockIds` is optional: a JSON list of 1 to 50 editor block ids (12 characters of `[0-9a-z]`, Hermes contract §2.1), consecutive blocks in doc order as the client sends them. It is only for kind `ask`; on `review` a non-empty list is refused with 422. Gaia validates the format and count only and stores it unchanged, an empty list as null. It is fixed after create. The forward to Ares (`POST /clio/requests`) adds `blockIds`; omitted or empty means no selection. |
| Rationale | Clio's Ask rewrites what the person selected and needs to know where to put the answer. Existence of the blocks is the collab server's to check, as it owns the doc state (D-007). |
| Consequence | Ares and Gaia change together: Ares accepts the field. The Prometheus Ask menu that sends it comes later (aprom-4540). |

### D-013 — Each doc has an AI mode: off, asked, mine or everywhere

| | |
|---|---|
| Status | Proposed |
| Decision | `Doc.aiMode` is one of `off`, `asked` (the default), `mine` and `everywhere`. `asked`: Clio acts only when someone uses Ask or Review. `mine`: Clio may also act unprompted, but only in blocks written by the person whose edit triggered it. `everywhere`: unprompted anywhere in the doc. `off`: no AI on the doc at all. The mode is per doc, not per person; a personal opt-out is a separate resource. `docBehavior` refuses any other value on create and update, and an empty value on create becomes `asked`. Changing it needs `doc.update`, like the doc's other settings, and `auditBehavior` records the old and new value. It is readable wherever the doc is (`doc.get`). Ares reads it with its service token (rbac D-066): `Doc` opts in to service `get` for the `ares` kind, limited to docs of projects whose `Projectai.enabled` is true; the token's scope must include `doc.get`, which a new `ares` client gets by default (rbac D-088). |
| Rationale | The people who work in a doc decide how far the AI may act on it, and a per-doc setting is simple to read and to enforce. Reading it with `doc.get` is a superset of those who can edit, accepted by the engineer. |
| Consequence | Existing docs become `asked` through the column default. The metadata declares the column nullable because migrate adds a column to an existing table without `NOT NULL` (models D-002); `docBehavior` always sets a value. Gaia enforces the mode on Docassist (D-014); Ares sees the mode only for AI-enabled projects. |

### D-014 — Clio logs its proactive runs in Docassist, within the doc's AI mode and people's opt-outs

| | |
|---|---|
| Status | Proposed |
| Decision | `Docassist.kind` is `ask`, `review` or `proactive`. `Docassist.aiMode` is copied from the doc at create, never taken from the payload (a doc without a mode counts as `asked`), and never changes. `DocassistRunPolicy` decides who may start each kind. Ask and review: the caller must not be the user of the project's acting agent (`Projectai.agentId`), the doc's mode must not be `off` (`ai_mode_off`), and `requestedBy` is the caller. Proactive: the caller must be the acting agent's user, the doc's mode must be `mine` or `everywhere` (`ai_mode`), and `requestedBy` is the person whose edit triggered the run (Ares Clio D-002, `actedFor`), sent by Clio. That person must be a member of the project and must not have opted out of the doc (`Docaioptout`, `opted_out`). These refusals answer 422 and save no row. A proactive run starts `running` and is not forwarded to Ares. It counts toward the user's (the trigger's) and the project's budgets, but not toward the rate limits, neither as a request checked nor as a request counted. Over a budget it is saved as rejected and answered 429, as for asked runs. The update rules are unchanged: only the acting agent's user updates a row. The create permission map is `['doccontent.update', 'docassist.create']` (rbac D-075, any one allows). `docassist.create` is meant only for the Clio agent's role, granted by hand (no seeds), and covered by that agent's `delegationScopes`. |
| Rationale | In proactive mode no person asks, so Clio logs its own runs. That keeps one log for budgets, audit and the AI metrics, split by kind and mode. The trigger, not Clio, is charged, so a person's budget covers the AI acting on their edits. Rate limits guard against people flooding requests; proactive runs follow edits and are bounded by the budgets. The agent's own permission lets Clio log runs on docs whose content it may not write directly (D-007). |
| Consequence | Under the permissive resolution mode (rbac D-011) a role with no `docassist.create` row is allowed it, and through the any-of it may create ask and review rows without `doccontent.update`. So every role other than Clio's needs an explicit deny row for `docassist.create`, as D-005 already requires for `doccontent.update`. Which blocks Clio may touch in `mine` is checked by Clio and the doc server, not Gaia. |

### D-015 — A doc's AI usage is counted per day from the log through a read-only Docassisttotal view

| | |
|---|---|
| Status | Proposed |
| Decision | `GET /api/v1/docassisttotal` (and `/{id}`) reads the database view `docassisttotals`, counted from the log itself (Docassist, Docassistdecision, Docaioptout) with no separate metrics store. One row per `projectId`, `docId` (hasOne `project`, `doc`), `day` (the UTC date of `dateCreated`) and `runKind`: `asked` for the ask and review runs a person starts, `proactive` for the runs Clio starts on its own (D-014). Columns: `runs` (the Docassist rows of that day and kind, whatever their status) and `rejectedRuns` (those refused over a limit, status `rejected`, D-011); `inputTokens`, `outputTokens` and `costUsd` (their usage summed, a run without usage counting 0); `accepted`, `edited`, `rejected` and `expired` (the Docassistdecision rows, not deleted, on the suggestions of those runs, counted on the day of their run whenever they arrived); `optOuts` (the Docaioptout rows of the doc created that day, including those withdrawn since); `optedOutNow` (the people opted out of the doc now, the same on every row of the doc). An opt-out only stops proactive runs (D-014), so `optOuts` is counted on the `proactive` row only: a day with opt-outs and no proactive run has a `proactive` row with `runs` 0. The row `id` is the md5 of `projectId:docId:day:runKind` cast to a uuid, stable across reads. Rows of deleted docs are left out. Read with the standard list, e.g. `query=((Docassisttotal.docId : X) AND (Docassisttotal.day >: 2026-12-01) AND (Docassisttotal.day <: 2026-12-31))`; the caller adds the rows up, there is no server-side sum over a range. The route allows GET only; a write is 404 like any route that does not exist. Reading is record-scoped through the Project group on `projectId` and authorized by `doc.get` (permission map, rbac D-075). |
| Rationale | People who can see a doc want to know how its AI is used, and the log already holds every run, decision and opt-out, so a view keeps one source of truth and follows the read-only view resources of Workspaces D-014 and D-020. Counting decisions on their run's day keeps a run and its outcomes on one row. Putting opt-outs on the proactive row keeps every column additive across rows, so summing a range never counts an opt-out twice. |
| Consequence | Files: `app/metadata/model/Docassisttotal.php`, `app/models/Docassisttotal.php`, `app/api/v1/controllers/DocassisttotalController.php`. The view is created by the migration from the model metadata. `optedOutNow` is a current value, not a daily count: do not add it up. A decision arriving days after its run changes that earlier day's row. No permission seed SQL ships: reading uses `doc.get`. |

### D-016 — Each doc may set limits for Clio's proactive runs; Gaia enforces the daily budget

| | |
|---|---|
| Status | Proposed |
| Decision | `Doc` has three nullable proactive limits: `aiOpenPerPerson` (int, open proactive suggestions per person), `aiExpiryMinutes` (int, when an unanswered suggestion expires) and `aiDailyBudgetUsd` (float, the daily budget of the doc's proactive runs). Null means the default. `docBehavior` refuses a value of 0 or below, a fraction for the two whole numbers, or a non-number (422), and stores an empty value as null. Changing them needs `doc.update`, like `aiMode`; they are readable wherever the doc is, the `ares` service read included. A null `aiDailyBudgetUsd` falls back to `proactiveDailyBudgetUsd` in `config/docs.php` (`DOCS_PROACTIVE_DAILY_BUDGET_USD`); no value there means no limit. `DocassistLimits` checks a proactive run against it after the project's budgets (D-011, D-014): the reason is `doc_budget`, hit when the `costUsd` of the doc's proactive Docassist rows created since midnight UTC has reached the budget. A run over it is saved as rejected and answered 429, under the same per-project advisory lock. Ask and review are not checked against it. The other two limits are Clio's to enforce, with their defaults in Ares' env. |
| Rationale | Gaia already counts Docassist cost and records refusals as rejected rows, so enforcing the daily stop there gives it a record in the log and the Docassisttotal view (D-015). The open-suggestion count and the expiry concern suggestions Clio holds, which Gaia does not track. |
| Consequence | Ares reads the limits with the doc (aa-5451). Like the other budgets, the doc budget is soft by the runs in flight. No Prometheus controls yet. |

### D-017 — API clients write doc content through a collab-server HTTP endpoint

| | |
|---|---|
| Status | Proposed |
| Decision | An API client (a person's tool, or an agent such as gaia-mcp) writes doc content through an HTTP endpoint of the collab server, not by writing `Doccontent` itself. The endpoint takes Markdown or HTML, converts it with the deltos schema, applies it to the live doc if the doc is loaded, and saves it with the caller's own token as a normal edit (D-002, D-003). Such a write is not a suggestion and needs no Docassist row. It respects the lock (D-005) and `doccontent.update`, and a replace takes a checkpoint version first (D-006). D-007 is narrowed to AI suggestions: AI changes that are suggestions still enter only through the doc server and are accepted by a person, while a client's own write is a direct edit made under that client's authority. |
| Rationale | The doc server holds the live Yjs state and the deltos schema, so only it can merge a write with what people are typing and keep the derived `html` and `plainText` in step (D-002). Saving with the caller's token keeps Gaia authoritative for access and `modifiedUser` (D-003). |
| Consequence | Gaia gains no new route or resource: content stays the `Doccontent` row the collab server saves. The endpoint itself is Hermes work (ah-5554). A caller without `doccontent.update`, or writing to a locked doc, is refused as in any other content write; a replace appears in the version history as a checkpoint. Out of scope: how agents author content, images and attachments, and doc hierarchy. |

### D-018 — Docs link to docs, across projects, with backlinks

| | |
|---|---|
| Status | Accepted (agaia-5551) |
| Decision | A `Doclink` (REST `/api/v1/doclink`) is a typed link from a source doc to a target doc: `sourceDocId`, `targetDocId`, `type` (`references` or `relates`), with the usual audit, user and date behaviours and soft delete. The docs may be in different projects. `docLinkBehavior` checks `DocLinkRules` on create: an unknown type, a self link, a missing or deleted doc, or a live link with the same source, target and type is refused with 422; the check runs under an advisory lock on the source doc, in the save's transaction, so two equal creates cannot both pass. It sets `projectId` (the source doc's project) and `targetProjectId` from the docs, whatever the request sends; type and docs cannot change afterwards (422). The link authorizes by the doc's permissions (RBAC D-075): `doc.update` creates, updates and deletes it, `doc.get` reads it. A writer must also see both docs' projects (`acl.references`), and a link is visible only when both docs' projects are in the reader's scope (RBAC D-087), so a link to a doc the reader cannot see is not shown, listed or included. `Doc` has `outgoingLinks` (by `sourceDocId`) and `backlinks` (by `targetDocId`), includable in reads. Deleting a doc soft-deletes its links at both ends. |
| Rationale | A project's documentation set refers to docs of other projects (Hermes and Gaia). A link is part of its source doc, so it needs no permissions an admin grants separately; the reader's view of the target doc decides whether the link may be shown. |
| Consequence | Links are not content: a locked doc (D-005) can still gain or lose links by someone with `doc.update`. No live events for links yet. Prometheus shows them in aprom-5552; gaia-mcp tools in adt-5555. |

### D-019 — An agent can be the AI agent of every project of its workspace

| | |
|---|---|
| Status | Accepted (agaia-5767) |
| Decision | `Agent.aiAllProjects` (bool, default off) makes the agent the acting agent (`Projectai.agentId`) of every live project of its workspace (Workspaces D-006). Turning it on covers each project in the agent's save transaction: the project's Projectai row is created, taken over (its limits stay) or, when it was deleted, brought back (`projectId` is unique among all rows), enabled with this agent. Turning it off, or deleting the agent, disables the rows of live projects the agent acts on; rows are never deleted. A project created in the workspace is covered after its save. A moved project whose acting agent is outside its new workspace has AI disabled, then the new workspace's covering agent covers it. Both run in a savepoint, are logged when they fail and never undo the project write. Only a workspace admin (`workspace.update`, D-003 of Workspaces) turns it on or off (403). An agent with it on must be live and delegable, also when its delegation scopes change, and is the only one of its workspace with it on (422): the check locks the workspace row, and a partial unique index on `workspaceId` backs it. The rules are `AgentAiCoverage`, the covering agent lookup `CoveringAgents`, the rows `WorkspaceAiCoverage`, run by `agentAiCoverageBehavior` (the agent's save) and `projectAiCoverageBehavior` (a project's create and move, in a `Savepoint`). |
| Rationale | An agent connected to a workspace should not need a Projectai row written by hand for each project before Clio answers. `Projectai.enabled` is also what the Mnemosyne service filters read (Doc, Doccontent, Issue, Comment, Docaioptout), so the switch keeps the rows in step instead of making docassist alone fall back to the workspace. |
| Consequence | Projectai stays the per-project record: a project's limits, and a project's AI turned off or given another agent by hand, which the next "on" takes over again. The switch writes AI settings for every project, hence the workspace-admin check rather than `projectai.*` per project. The rules are checked when the agent is saved: an agent whose account is disabled while the switch is on keeps its rows until it is turned off, and new projects then fail to be covered (logged); runtimes serve only live agents (the Agent service filter), so no run starts for it. Turning it on in a large workspace saves one row per project inside the agent's save. Prometheus shows the toggle in aprom-5768. |
