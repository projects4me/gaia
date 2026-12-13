# Agent Memory Contract

The shapes behind the agent memory decisions (decisions.md in this folder, agaia-5619): the two Gaia records,
the memory block an agent ends its turn with, the plan's Decisions field, what a fresh session is given,
consolidation, and the session settings. Implementation issues are planned from this document; a change to it is
a contract change.

Sizes are in characters, measured in the runner; "about N tokens" is the intent (4 characters ≈ 1 token).

---

## 1. Records

Both are ordinary Gaia resources: metadata in app/metadata/model, CRUD through `core/mvc/controllers/RestController.php`,
GUID ids, soft deletes, camelCase columns, ACL group Project (scoped by the agent's workspace: a person sees the
rows of agents whose workspace has a project they belong to; agaia-5627, decisions D-010). No permission seed SQL ships with them (the reviewer grants permissions); api-tester acl cases do.

### 1.1 Agentstate (working state: one agent, one subject)

| Field | Type | Notes |
|---|---|---|
| id | varchar (GUID) | |
| agentId | varchar | the `Agent`; required |
| workspaceId | varchar | the agent's workspace, copied from the `Agent` on create by the server; never changes; the ACL scope (agaia-5627, D-010) |
| subjectType | varchar | `idea` or `issue`; required |
| subjectId | varchar | the idea's or issue's id; required |
| body | text | JSON, section 2.1 (the `state` object); at most 8,000 characters (about 2K tokens) |
| version | int | starts at 1, +1 on every write; a write naming an older version is refused (409) |
| sessionId | varchar | the Claude session of the turn that wrote it (for tracing only) |
| createdUser, createdUserName, modifiedUser, modifiedUserName, dateCreated, dateModified, deleted | standard | |

- One live row per (agentId, subjectType, subjectId): the row is updated in place, never appended.
- Only the agent's own user writes it (`Agent.userId` = the caller). People with the project permission can
  read it (to see what the agent believes) and delete it (to make the agent start the subject afresh).

### 1.2 Agentlesson (lessons: one agent, across subjects)

| Field | Type | Notes |
|---|---|---|
| id | varchar (GUID) | |
| agentId | varchar | the `Agent`; required |
| workspaceId | varchar | the agent's workspace, copied from the `Agent` on create by the server; never changes; the ACL scope (agaia-5628, D-011) |
| kind | varchar | `preference` (the engineer's standing wish), `practice` (what works), `mistake` (what not to repeat) |
| text | text | one lesson, at most 300 characters, phrased as an instruction to the agent |
| evidence | text | JSON list of subject references, e.g. `[{"type":"idea","id":"…"}]`; at least one |
| status | varchar | `candidate` (proposed in a turn), `active` (loaded into sessions), `retired` |
| weight | int | how many consolidations kept it or merged others into it; orders the loaded set |
| mergedInto | varchar | for a retired lesson merged into another, that lesson's id |
| createdUser … deleted | standard | |

- Candidates are written by the agent's turns (section 2); only consolidation (section 5) makes a lesson
  active or retired. People with the project permission can read, edit and retire lessons: an engineer's
  correction wins. Gaia enforces it: only the agent's own user creates a lesson (always a candidate, weight 0), and
  people may edit its kind, text and evidence or set it `retired`, not activate it or change its weight or
  `mergedInto` (those are the agent's user, i.e. consolidation).

---

## 2. The memory block

The last thing in every reply, after any plan or screen blocks, exactly one fenced block, valid JSON:

````
```agent-memory
{
  "state": {
    "status": "Plan v3 created (aprom-5513, aprom-5514); waiting for the engineer to test on a phone.",
    "decisions": ["Header is fixed on every width.", "Tablets keep the desktop layout."],
    "rejected": [{"option": "A hamburger-only header on phones", "why": "the engineer wants a bottom tab bar"}],
    "open": ["Which page the Search tab opens on phones."]
  },
  "lessons": [
    {"kind": "preference", "text": "One issue per reported problem, even when tiny; never bundle fixes."}
  ]
}
```
````

### 2.1 state (required)

| Key | Rule |
|---|---|
| status | text, at most 500 characters: where the subject stands now |
| decisions | list, at most 15 items of at most 300 characters: what is agreed and still holds |
| rejected | list, at most 15 of `{option, why}`, each at most 300 characters: options turned down, so they are not proposed again |
| open | list, at most 10 items of at most 300 characters: questions waiting on someone |

- The whole `state` replaces the stored body (the agent rewrites it, dropping what no longer holds); at most
  8,000 characters serialised.
- A turn that changes nothing still sends the block (the same state); version still increments.

### 2.2 lessons (optional)

At most 3 candidates per turn, each `{kind, text}` with the rules of 1.2; the runner adds the current subject as
evidence. A candidate whose text matches an existing lesson (case- and space-insensitive) adds evidence to it
instead of creating a row.

### 2.3 Handling

- The runner removes the block from the reply before posting it; it is never shown in the conversation.
- Invalid or missing block: one correction round, like the plan block ("Reply with only the corrected
  agent-memory block"); if that fails too, the reply is posted, the previous state is kept, and the failure is
  logged on the run.
- Written only when the reply is posted to the real subject. A replay, simulation or test run writes nothing
  (the runner is started with memory writes off), and neither does a turn that was stopped.

---

## 3. The plan's Decisions field

The nestor-plan block gains one key:

| Key | Rule |
|---|---|
| decisions | list, at most 8 items of at most 300 characters: what this plan assumes was agreed, and the main option it turned down and why |

Optional when reading (plans made before it have none), required in the role prompt for every new plan. It is
stored inside the Ideaplan body JSON (`app/metadata/model/Ideaplan.php`, unchanged), so no schema change.

---

## 4. The fresh-session context

What the first prompt of a fresh session (decisions.md D-002) carries, in this order, each part only when it has
content. The role prompt and lessons go in the system prompt; the rest in the first user prompt.

| # | Part | Source | Limit |
|---|---|---|---|
| 1 | Role prompt | `Agent.rolePrompt` | as stored |
| 2 | Lessons | active Agentlesson rows of the agent, highest weight first | 12,000 characters (about 3K tokens); the rest are left out |
| 3 | Note from the runner | e.g. "The engineer approved plan v4 and these issues were created: …" | |
| 4 | Working state | the subject's Agentstate body, rendered as four short lists | 8,000 |
| 5 | Created plans | one line per created plan: version, summary (300), its Decisions (8 × 300), issues as reference + subject (120 each) | |
| 6 | Latest proposed plan | if one is proposed after the last created plan: its summary and issue subjects | |
| 7 | Conversation | engineer and agent messages from the engineer's request that led to the latest created plan, at most 20, each cut to 1,500 | |
| 8 | Pointer | "Anything older is in the idea's thread (gaia_get_idea); read it only if you need it." (for an issue: its comments) | |
| 9 | The new messages | the engineer's messages this turn answers | |

For an issue subject, part 5 and 6 are left out and part 7 is the issue's comments since the agent's last handoff.

---

## 5. Consolidation

| Item | Rule |
|---|---|
| Trigger | after a memory write, when the agent has 10 or more candidates, or active + candidate text is over 16,000 characters |
| Run | a separate run of the same agent with no subject, given every active and candidate lesson (with evidence counts) and no tools |
| Output | one block: the new active set (each item either an existing id kept, or a new text with the ids it merges), at most 12,000 characters in all |
| Effect | kept and new items become `active` (weight +1, or the sum of the merged weights for a merge); merged ones are `retired` with `mergedInto`; candidates not taken are `retired` |
| Never | invent a lesson without evidence from the input, or touch working state |

A failed or invalid consolidation changes nothing; candidates wait for the next trigger.

---

## 6. Session settings

Kept in the agent's `Agent.modelConfig` JSON, under `session`, with these defaults:

```json
{"session": {"idleMinutes": 55, "maxContextTokens": 150000, "resetOnCreatedPlan": true}}
```

- `idleMinutes`: a session idle longer than this is not resumed; the turn starts fresh.
- `maxContextTokens`: a session whose last run peaked above this is not resumed.
- `resetOnCreatedPlan`: a plan whose issues are all created and linked ends the session.
