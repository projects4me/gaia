# Issue decisions (Gaia)

Agreed decisions for the rules an issue's own data follows, whoever writes it: the REST API, workflow runs,
agents or any other writer.

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | The `Issue` model and the libraries in `core/libs/issues/` |
| Primary code | `core/libs/issues/IssueLookupRules.php`, `core/mvc/models/behaviors/issueLookupBehavior.php` |

---

## How to use this file

- Add a new decision whenever a rule for issue data is agreed or changed.
- Mark open questions separately so they are not treated as settled policy.

---

## Architecture decisions

### D-001 — Gaia checks an issue's lookup fields on every save and gives a new issue a priority and a status

| | |
|---|---|
| Status | Accepted |
| Decision | `IssueLookupRules` is the one owner of the rules for an issue's lookup fields, and `issueLookupBehavior` applies them to every save of an `Issue`, so REST writes and workflow writes (`WorkflowRecords`) get the same checks. `priority` must be a key of the priority catalog; an exact label is stored as its key (`IssuePriorities::normalise()`, "Medium" becomes `medium`). `statusId` must be a live status of the issue's project or a global one (no project), and the denormalised `status` column takes its name. `typeId` must be a live issue type of the project or a global one. `milestoneId` must be a live milestone of the project, or empty. The lookups themselves live in `IssueLookups`, which the workflow steps read through too. A new issue without a priority gets `medium`; one without a `statusId` gets the status its `status` name names in the project, else the project's first status by sortOrder, else the first global one. On create every lookup field is checked; on update only the ones that changed. Each bad field gets one readable message, e.g. `Priority "Urgent" is not one of blocker, critical, high, medium, low.`, and the save is refused. |
| Why | Gaia owns issue data, but only Prometheus's forms checked these fields, so workflows and other writers could store values no screen understands (aprom-5967 got priority "Medium" and no status). A model behaviour covers every writer at once. Checking only changed fields on update keeps issues that already hold an old value (a legacy priority such as `lowest`) editable. REST never set `status` before: only the database triggers did, and the update trigger misses a change away from a NULL `statusId`. |
| Consequences | A writer sending an unknown priority or a status, type or milestone of another project is refused with the message, where before the value was stored. Existing bad rows stay as they are until one of those fields is changed. Moving an issue to another project does not re-check its status, type or milestone: they keep the old project's values until one of them is changed. Owner and assignee are not checked for project membership yet: `MemberRemoval` hands issues over across a workspace's projects and non-member admins and agents create issues as owner, so that rule waits for its own decision (agaia-5969 thread). |
