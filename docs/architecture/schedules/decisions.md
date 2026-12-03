# Schedules decisions (Gaia)

Agreed decisions for Gaia's periodic work: who keeps time, how a tick is
recorded and what a handler may assume.

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | Named schedules ticked by Hermes |
| Primary code | `app/metadata/schedules.php`, `core/libs/schedules/ScheduleRegistry.php`, `core/mvc/models/behaviors/scheduletickBehavior.php`, `app/models/Scheduletick.php` |

---

## How to use this file

- Add a new decision whenever schedule behaviour is agreed or changed.
- Mark open questions separately so they are not treated as settled policy.

---

## Architecture decisions

### D-001 — Hermes is the clock; Gaia records one tick per name and slot

| | |
|---|---|
| Status | Accepted (agaia-5292) |
| Decision | Gaia runs no cron. Hermes, which is always running, posts a tick for each named schedule on its interval: `POST /api/v1/scheduletick` with its service token and the body `{"name": "docs.reconcile", "slot": "2026-12-03T10:00:00Z"}`, where `slot` is the scheduled time cut to the schedule's interval (a whole multiple of it since the Unix epoch, UTC). Gaia records each tick as a `Scheduletick` row (`name`, `slot`, `status` received/done/failed, `serviceClientId`, `dateCreated`). The registry `app/metadata/schedules.php` lists the known names and their intervals (`ScheduleRegistry`); `scheduletickBehavior` refuses an unknown name, a slot that is not an ISO 8601 date and time and a slot off the interval (422), and stores a new tick as `received` in UTC. A unique index on (`name`, `slot`) refuses a second tick of the same slot: `Scheduletick::save()` answers the unique violation with 409, and nothing is read before the insert. The resource is service only (Rbac D-076): `acl.service` opens `get` and `create` to the `hermes` kind, which writes only `name` and `slot` and reads only the ticks it posted; `acl.users` false closes it to user and agent tokens (Rbac D-077). The registry is exported as `docs/generated/schedules.json`. |
| Why | Periodic work (thinning doc versions now, workflow schedules and timeouts later) needs a clock, and a cron inside Gaia's containers would be one more process to deploy and watch. Hermes already runs all the time. Letting the database decide on (`name`, `slot`) makes the tick idempotent: two Hermes replicas, or a retry, posting the same slot record it once, with no race between a read and a write. |
| Consequences | Missed ticks are not replayed: while Hermes or Gaia is down no tick is recorded, and the next tick is for the current slot only. So a handler must be safe to repeat and must catch up on whatever is due when it runs, rather than doing only one slot's worth of work. Hermes logs a 409 and moves on. Hermes' schedule allowlist must match the registry (names and intervals); `docs/generated/schedules.json` lets its CI check that. A kind's default scopes include `scheduletick.get` and `scheduletick.create` for new hermes enrollments; an existing hermes client needs them added by hand. Running the handlers is a later issue (agaia-5293); purging old ticks is not decided. |

## Open questions

Track unsettled policy here. Do not generate tests from these until accepted.

- How long ticks are kept, and who purges them.

## Change log

| Date | Change |
|------|--------|
| 2026-12-03 | D-001: Hermes posts named schedule ticks; Gaia records one per (`name`, `slot`) (409 on a repeat), refuses unknown names and slots off the interval, and leaves catching up to the handlers |
