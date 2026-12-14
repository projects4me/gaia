# Schedules decisions (Gaia)

Agreed decisions for Gaia's periodic work: who keeps time, how a tick is
recorded and what a handler may assume.

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | The Hermes clock heartbeat (the tick-driven schedule registry was removed in agaia-5678) |
| Primary code | `core/libs/clock/ClockState.php`, `core/mvc/models/behaviors/clocktickBehavior.php`, `app/models/Clocktick.php` |

---

## How to use this file

- Add a new decision whenever schedule behaviour is agreed or changed.
- Mark open questions separately so they are not treated as settled policy.

---

## Architecture decisions

### D-001 — Hermes is the clock; Gaia records one tick per name and slot

| | |
|---|---|
| Status | Superseded by Clock D-001 (agaia-5678 removed the Scheduletick resource, its registry and the tick-driven handler dispatch; schedules are rows in Gaia and fire as `schedule.fire` jobs) |
| Decision | Gaia runs no cron. Hermes, which is always running, posts a tick for each named schedule on its interval: `POST /api/v1/scheduletick` with its service token and the body `{"name": "docs.reconcile", "slot": "2026-12-03T10:00:00Z"}`, where `slot` is the scheduled time cut to the schedule's interval (a whole multiple of it since the Unix epoch, UTC). Gaia records each tick as a `Scheduletick` row (`name`, `slot`, `status` received/done/failed, `serviceClientId`, `dateCreated`). The registry app/metadata/schedules.php lists the known names and their intervals (ScheduleRegistry); `scheduletickBehavior` refuses an unknown name, a slot that is not an ISO 8601 date and time and a slot off the interval (422), and stores a new tick as `received` in UTC. A unique index on (`name`, `slot`) refuses a second tick of the same slot: Scheduletick::save() answers the unique violation with 409, and nothing is read before the insert. The resource is service only (Rbac D-076): `acl.service` opens `get` and `create` to the `hermes` kind, which writes only `name` and `slot` and reads only the ticks it posted; `acl.users` false closes it to user and agent tokens (Rbac D-077). The registry is exported as docs/generated/schedules.json. |
| Why | Periodic work (thinning doc versions now, workflow schedules and timeouts later) needs a clock, and a cron inside Gaia's containers would be one more process to deploy and watch. Hermes already runs all the time. Letting the database decide on (`name`, `slot`) makes the tick idempotent: two Hermes replicas, or a retry, posting the same slot record it once, with no race between a read and a write. |
| Consequences | Missed ticks are not replayed: while Hermes or Gaia is down no tick is recorded, and the next tick is for the current slot only. So a handler must be safe to repeat and must catch up on whatever is due when it runs, rather than doing only one slot's worth of work. Hermes logs a 409 and moves on. Hermes' schedule allowlist must match the registry (names and intervals); docs/generated/schedules.json lets its CI check that. A kind's default scopes include `scheduletick.get` and `scheduletick.create` for new hermes enrollments; an existing hermes client needs them added by hand. A tick only records the time and notifies (agaia-5647): in the same transaction as the insert (agaia-5652, PP-001), `scheduletickJobBehavior` queues a `schedule.handler` job on the bulk lane (idempotency key `<name>:<slot>`, payload `name` and `slot`), and Gaia answers 201 without running the handler. The durable runtime's worker (ScheduleTickHandler) looks the handler up in the registry, runs it within the job's time budget and sets the tick to `done` or `failed`; a tick stays `received` until the worker has run it, and a failed handler is recorded, not retried, since the next tick catches up. Scheduletick::save() runs the insert in a transaction, or joins the caller's (`TransactionScope::join()`), so the tick and its job commit or roll back together: if queuing fails, no tick is recorded and the request reports the error, so Hermes' next post of the slot records it; a refused insert (409) queues nothing. Purging old ticks is not decided. |

### D-002 — Gaia keeps the last clock tick per subscriber and notifies the workers

| | |
|---|---|
| Status | Accepted (agaia-5641) |
| Decision | Hermes posts its heartbeat (Process Platform PP-004) as `POST /api/v1/clocktick` with its service token and the body `{"subscriber": "gaia", "sequence": 81234, "at": "2026-12-14T18:00:00.000Z", "intervalSeconds": 1}`. Gaia keeps one `clock_state` row per subscriber (`Clocktick`: `subscriber` unique, `sequence`, `at`, `intervalSeconds`, `lastTickAt`), never a row per tick. `clocktickBehavior` refuses a subscriber that is not in `clock.subscribers` (`config/clock.php`, `ClockSubscribers`), a sequence that is not a whole number from 0, an interval that is not a whole number of seconds from 1 and an `at` that is not an ISO 8601 date and time (422); `at` is stored in UTC. `Clocktick::save()` then hands the tick to `ClockState`, which runs one statement in one round trip: `WITH up AS (INSERT ... ON CONFLICT (subscriber) DO UPDATE ... WHERE clock_state."at" < EXCLUDED."at" RETURNING id) SELECT id, pg_notify('p4m_clock', subscriber) FROM up UNION ALL SELECT id FROM clock_state WHERE subscriber = ? AND NOT EXISTS (SELECT 1 FROM up)` (bound parameters, `lastTickAt` the database's `now()` in UTC, no read before the write). `at` is aligned to the wall clock, so it names the slot: with several Hermes replicas sending their own sequences, a slot already recorded changes nothing and sends no notification, and a tick for an older slot never moves `lastTickAt` back. The sequence is stored but never compared, and a restart is no longer logged. The response is 201 either way; it carries the id of the subscriber's row (the union's second branch reads it in the same statement when the tick wrote nothing). The resource is service only: `acl.service` opens only `create` to the `hermes` kind, which writes `subscriber`, `sequence`, `at` and `intervalSeconds`; `acl.users` false closes it to user and agent tokens (Rbac D-077). The endpoint does nothing else. |
| Why | At one tick a second, a row per tick would be 86,400 rows a day for no use: what workers and the watchdog need is the last tick. Due work is always computed from the database clock (`dueAt <= now()`), so a late or missing tick only delays work; the tick wakes the workers, it does not decide what is due. The notification is sent by the same single statement that writes the row (and is delivered on the caller's commit), so a woken worker always sees the tick. `lastTickAt` comes from the database, not from Hermes, so Hermes' drift does not move it; `at` is kept, to the second, for coarse drift checks only; it names the slot, so a tick for a slot already recorded (another Hermes replica) or an older one (a retry or slow request finishing late) changes nothing and notifies no one. |
| Consequences | Workers `LISTEN p4m_clock` (the payload is the subscriber) and claim due work on each notification (agaia-5642 and later). The column names follow the request (`subscriber`, `sequence`, `at`) rather than the design doc's `name`, `lastSequence`, `senderAt`, so the resource reads and writes the same names. Hermes' clock registry and `clock.subscribers` must name the same subscribers; a kind's default scopes include `clocktick.create` for new hermes enrollments, and an existing hermes client needs it added by hand. Hermes gets no `get`: the 201 carries the row's id but no attributes. Schedules as data, misfire policies, expectations, the watchdog and the reaper are later issues. Shipped together with the Hermes clock heartbeat (contract change). |

## Open questions

Track unsettled policy here. Do not generate tests from these until accepted.

- How long ticks are kept, and who purges them.

## Change log

| Date | Change |
|------|--------|
| 2026-12-03 | D-001: Hermes posts named schedule ticks; Gaia records one per (`name`, `slot`) (409 on a repeat), refuses unknown names and slots off the interval, and leaves catching up to the handlers |
| 2026-12-13 | D-002: Hermes posts its clock heartbeat; Gaia upserts one `clock_state` row per subscriber and runs NOTIFY p4m_clock in the same transaction; unknown subscribers and malformed ticks get 422 |
| 2026-12-13 | D-001: the tick queues a `schedule.handler` bulk job instead of running the handler inline; the worker runs it and sets the tick's status. The tick and the job are not yet atomic, see agaia-5652 |
| 2026-12-13 | D-001: the tick and its `schedule.handler` job are saved in one transaction (agaia-5652); a job that cannot be queued fails the request and leaves no tick, instead of a `failed` tick and 201 |
| 2026-12-13 | D-002: the tick is one statement; a slot (`at`) already recorded, or an older one, changes nothing and notifies no one, so several Hermes replicas record and notify once per slot; the sequence is no longer compared and the restart log is dropped (agaia-5672) |
