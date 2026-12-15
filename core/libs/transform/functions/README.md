# Transform function groups

Each catalog group lives in its own `<Group>Functions.php` here, as the class
`Gaia\Libraries\Transform\Functions\<Group>Functions` implementing
`Gaia\Libraries\Transform\FunctionGroup`. `TransformCatalog::discover()` finds
every such file, so adding a group never edits a shared registry
(Transform D-005).

A group also ships:

- `tests/fixtures/transform/catalog/<name>.json`: the group's functions as
  `FunctionDefinition::describe()` writes them (`TransformCatalogTest` checks
  the PHP catalog equals these files);
- `tests/fixtures/transform/<name>.json`: its conformance cases, run by
  `TransformConformanceTest` and by the JavaScript library's tests.

Adding a function keeps `TransformCatalog::VERSION`; changing a function's
signature or behaviour bumps it (Transform D-007).
