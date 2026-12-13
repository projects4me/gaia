# Agent Memory Decisions

Agreed decisions for how an agent keeps what it knows between Claude sessions: when a session ends, what the
agent remembers, who writes it, where it is stored and what a fresh session is given. Add a new decision whenever
behavior is agreed or changed. The record shapes and the fresh-session context are fixed in the contract
(agaia-5620).

| Field | Value |
|-------|-------|
| Status | Accepted (2026-12-13); implementation not started, the Talos stopgap below is live |
| Scope | Gaia agent records (`Agent`) and the agent runtime that runs them; Agent Nestor first, every agent later |
| Primary code | `app/metadata/model/Agent.php`, `app/metadata/model/Ideaplan.php`; today's runner is Talos in dev-tools |

---

## Why

Agent Nestor resumed one Claude session per idea for the idea's whole life, so every turn replayed the whole
conversation and every tool result again. Idea a5caa1d06b1c ("General Ui": 21 turns, 16 approved plans, 59 issues)
grew from 78K to 365K tokens of context and cost $29.85. Two effects compound:

- **Size.** Each turn, and each tool step inside it, reads the whole context. Cached reads are cheap per token,
  but 300K tokens per step adds up.
- **Gaps.** The prompt cache lasts about an hour. After a longer gap the whole context is cached again at the full
  write price: five turns after a gap cost $2.65–3.68 each, one of them ($2.90) for a single step that only
  re-cached 354K tokens. The cache lifetime is not ours to change; what is ours is how much there is to re-cache.

The replay experiment (agaia-5621) ran four of that idea's turns again as fresh sessions, starting from the plans
created so far and the latest exchange: $3.59 against the recorded $10.65, peak context 52–87K against 174–354K,
and the same plan where the code had not moved on since. A fresh session spends 50–85K tokens re-orienting (map,
issue index, code), far less than re-caching a long session.

---

## Architecture decisions

### D-001 — A Claude session is disposable; continuity is the agent's memory

| | |
|---|---|
| Status | Accepted |
| Decision | An agent's Claude session is a cache of one stretch of work, not its record. What must survive between sessions is kept as agent memory (D-003) and in the tracker (ideas, plans, issues, comments). Ending a session loses nothing that matters. |
| Rationale | A session that lives as long as its subject grows without bound and is re-cached after every gap (see Why). The tracker already holds what was decided and done; memory holds the rest. |
| Consequence | The runner may end a session whenever that is cheaper (D-002). Nothing reads old transcripts to recover state. |

### D-002 — When a session ends

| | |
|---|---|
| Status | Accepted |
| Decision | A session ends (the next turn starts fresh) when: (1) a plan's issues are all created and linked, or (2) between such points, the next turn would resume a session that has been idle longer than the cache window (55 minutes, as Talos' resumeMaxIdleMinutes already uses for issue sessions) or whose context is above a limit (150K tokens). A failed or partial plan keeps the session. |
| Rationale | A created plan is a natural checkpoint: the plan and its issues carry what was agreed (idea a5caa1d06b1c had 16 of them in 21 turns). The second trigger covers long discussions between plans and resumes that would pay a full re-cache anyway. |
| Consequence | Trigger (1) is live in Talos as a stopgap (adt-5622, D-009). Trigger (2) and the limit values are the runtime's, and are tuned from run data. |

### D-003 — Two kinds of memory: working state and lessons

| | |
|---|---|
| Status | Accepted |
| Decision | **Working state** belongs to one agent and one subject (an idea, an issue): decisions made, options rejected and why, open questions, where things stand. **Lessons** belong to one agent across its subjects: what went well, what did not, the engineer's standing preferences, mistakes not to repeat. |
| Rationale | A fresh session needs the subject's state to continue it and the agent's experience to work well. The two change at different rates and have different readers. |
| Consequence | Nestor's knowledge map (an unbounded, unconsolidated file of about 250 KB) is in effect both kinds mixed with code notes; its preferences and lessons move to lessons, and its code facts stay a lookup aid, not memory loaded into every session. |

### D-004 — The agent writes its memory at the end of each turn

| | |
|---|---|
| Status | Accepted |
| Decision | Each turn ends with a memory block in the agent's reply (beside the plan block): the subject's full working state, replacing the previous one, and any new lesson candidates. The runner validates and stores it; the block is not shown in the conversation. |
| Rationale | At the end of a turn the context is still cached, so writing memory costs only its output tokens. A separate summarising run after the fact would read the whole context again, possibly uncached. |
| Consequence | Memory is only ever written from a real turn on a real subject. Replays, simulations and tests never write memory (the agaia-5621 replays, run against the live knowledge map, wrote notes about conversations that never happened). |

### D-005 — Memory has a size budget and is consolidated

| | |
|---|---|
| Status | Accepted |
| Decision | Working state is replaced, never appended, and has a limit (about 2K tokens). Lessons have a budget (about 3K tokens loaded per session). When candidates push lessons over budget, a consolidation run merges duplicates, generalises, and drops what no longer applies; it runs on the agent's own lessons only, outside any subject's turn. |
| Rationale | Memory that only grows ends up where the session was: large, re-read every time, and with the important part buried (the replay bundled two problems into one issue against a preference that sat in the map, not in loaded memory). |
| Consequence | Exact limits, the consolidation trigger and its prompt are in the contract (agaia-5620). |

### D-006 — Stored in Postgres as Gaia records; no Redis

| | |
|---|---|
| Status | Accepted |
| Decision | Working state and lessons are Gaia resources linked to the `Agent` (and, for working state, to the subject), stored in Postgres, read and written through the REST API with the agent's own token like any other record. No separate Redis or vector store now; pgvector only if retrieval by meaning is needed later. |
| Rationale | Reading memory is not the slow or costly part: a turn takes 30–200 seconds and costs dollars, a few KB from Postgres takes milliseconds. The cost is the tokens memory adds to the prompt, which a faster store does not change. Gaia records get ACL, audit and backups for free, and agents are moving to Gaia records run by the runtime. |
| Consequence | Two new resources (names and fields in agaia-5620). No new service to run. |

### D-007 — What a fresh session is given

| | |
|---|---|
| Status | Accepted |
| Decision | In order: the agent's role prompt, its lessons, the subject's working state, the plans created from the subject (version, summary, issues), the latest proposed plan if any, and the conversation from the request that led to the latest created plan (at most 20 messages). Anything older stays readable on demand (for an idea, gaia_get_idea). |
| Rationale | The tracker and memory together carry what a resumed session knew; the replay showed a fresh session grounding itself in the tracker rather than its transcript. |
| Consequence | Approved plans gain a short Decisions section (agaia-5620), so a created plan also carries its rationale when working state is missing or thin. |

### D-008 — Agent memory is not Mnemosyne

| | |
|---|---|
| Status | Accepted |
| Decision | Mnemosyne holds shared knowledge about the workspace (code, docs, issues), built for every reader. Agent memory holds one agent's own experience and state. They stay separate concepts and stores; an agent may read both. |
| Rationale | Different owners, writers and lifetimes: Mnemosyne is rebuilt from sources, agent memory is written by the agent and consolidated. |
| Consequence | Code facts an agent learns belong in Mnemosyne's sources (docs, code), not in lessons. |

### D-009 — The Talos approval reset is a stopgap

| | |
|---|---|
| Status | Accepted |
| Decision | Talos closes Nestor's session when an approved plan is created, and starts the next turn from the created plans and the latest exchange (adt-5622). It keeps no working state or lessons. |
| Rationale | It captures most of the saving now (D-002 trigger 1) without building memory into Talos, whose orchestration is moving to the Gaia runtime. |
| Consequence | The runtime replaces it when it runs Nestor; Talos gets no further memory logic. |

### D-010 — Working state is scoped to the agent's workspace (agaia-5627)

| | |
|---|---|
| Status | Accepted |
| Decision | `Agentstate` carries `workspaceId`, copied from the agent on create and never changed. People read and delete a state when they are members of any project of that workspace (ACL group Project, binding `workspaceId` to the workspace of each accessible project). Only the agent's own user (`Agent.userId`) creates or updates one (403 otherwise); a delete is open to people with `agentstate.delete`. A write must name the stored `version` (409 when older), a second live row for an agent and subject is 409, and `body` is a JSON object of at most 8,000 characters (422). The rules live in `Gaia\Libraries\AgentMemory\AgentStateRules`, called from `agentstateBehavior`. |
| Rationale | Planning in one project of a workspace can affect the others, so what an agent believes is visible to the whole workspace team, and an agent belongs to a workspace, not to one project. |
| Consequence | Contract 1.1 gains the derived `workspaceId` field. No permission seed SQL ships; the reviewer grants `agentstate.*`. A person outside the workspace's projects cannot read the row (404). Uniqueness is checked in the domain, not by an index (soft deletes), so two creates racing for one subject can both pass. |

### D-011 — Lessons follow the working state's scope and writer rules (agaia-5628)

| | |
|---|---|
| Status | Accepted |
| Decision | `Agentlesson` carries `workspaceId` (copied from the agent on create, never changed) as its ACL scope, like `Agentstate` (D-010). Only the agent's own user creates one, always as a `candidate` with weight 0 (403 otherwise, 422 for an active, weighted or merged new lesson). `kind` is preference, practice or mistake; `text` is at most 300 characters; `evidence` is a JSON list of at least one `{type: idea\|issue, id}`. People with the project permission read, edit and retire a lesson; only the agent's user (consolidation) activates it, changes its weight or sets `mergedInto` (a retired lesson merging into another live lesson of the same agent). The rules live in `Gaia\Libraries\AgentMemory\AgentLessonRules`, called from `agentlessonBehavior`. |
| Rationale | What an agent has learned is visible to the whole workspace team, and an engineer's correction wins without letting a person forge consolidation results. |
| Consequence | Contract 1.2 gains the derived `workspaceId` field. No permission seed SQL ships; the reviewer grants `agentlesson.*`. |
