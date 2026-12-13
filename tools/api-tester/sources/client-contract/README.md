# client-contract

Client/frontend-derived inputs for the optional `generate-client-apis.php` baseline.

| File | Purpose |
|---|---|
| `test-candidates.json` | Prioritized endpoint backlog used by `generate-client-apis.php` |

Note: the `apis/client/` catalog is hand-tuned and is the source of truth. Re-running `generate-client-apis.php` overwrites `apis/client/000-existing.json` with a naive baseline (mutations disabled). Prefer editing the catalog files directly.
