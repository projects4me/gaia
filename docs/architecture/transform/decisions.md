# Transform language decisions (Gaia)

Agreed decisions for the transform language's PHP library: the closed,
declarative expression language that conditions, transform steps and
integration mappings use (PP-011, Gaia doc *Process Platform — Transform
language*).

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | Expression trees, their validation and evaluation, limits, the versioned function catalog and the conformance fixtures shared with the JavaScript library |
| Primary code | `core/libs/transform/ExpressionValidator.php`, `core/libs/transform/ExpressionNode.php`, `core/libs/transform/Evaluator.php`, `core/libs/transform/Evaluation.php`, `core/libs/transform/FunctionCall.php`, `core/libs/transform/ContextValue.php`, `core/libs/transform/TransformTypes.php`, `core/libs/transform/Decimal.php`, `core/libs/transform/FunctionDefinition.php`, `core/libs/transform/FunctionGroup.php`, `core/libs/transform/TransformCatalog.php`, `core/libs/transform/TransformError.php`, `core/libs/transform/TransformLimits.php`, `config/transform.php`, `tests/fixtures/transform/core.json`, `tests/fixtures/transform/catalog/version.json`, `core/libs/transform/functions/StringFunctions.php`, `core/libs/transform/functions/TextFunctions.php`, `core/libs/transform/functions/HtmlText.php`, `core/libs/transform/functions/MarkdownText.php` |

---

## How to use this file

- Add a new decision whenever the language's behaviour is agreed or changed.
- Mark open questions separately so they are not treated as settled policy.

---

## Architecture decisions

### D-001 — An expression is a JSON tree, never text the server parses

| | |
|---|---|
| Status | Accepted (agaia-5794, PP-011) |
| Decision | Expressions are stored and sent as decoded JSON trees. The server validates the tree (`ExpressionValidator`) and evaluates it (`Evaluator`); it has no text grammar, no `eval` and no sandbox. A readable text syntax, if it ever comes, compiles to the tree in the browser. |
| Why | A JSON tree is parsed identically by PHP and JavaScript, so the two implementations differ only in their functions; a text grammar would have to be parsed twice with the same edge cases. |
| Consequences | Callers decode JSON with objects as associative arrays (a `stdClass` is accepted too). In PHP an empty object and an empty list decode to the same `[]`, so an empty array matches both `list` and `object` (`TransformTypes::matches()`). |

### D-002 — Three forms, one-key objects are forms, and objects with one key are wrapped

| | |
|---|---|
| Status | Accepted (agaia-5794) |
| Decision | `ExpressionValidator::validate()` reads a tree as: a string, boolean, null or integer within ±2^53 is a literal (a whole float such as `2.0` is the integer `2`; a number with a fraction is refused and must be `{"decimal": "12.50"}`, kept as a `Decimal` with its scale); `{"field": "a.b"}` is a field reference; any other object with exactly one key is a call `{"<function>": [arguments]}` whose arguments must be a JSON array. A JSON array is a list of expressions; an object with no key or several keys is an object whose values are expressions (a `valueMap` table); `{"object": {...}}` writes any object, and is the only way to write one with a single key. `field`, `decimal` and `object` are reserved and cannot be function names (`FunctionDefinition::RESERVED_NAMES`). The validator checks that a called function exists, that the argument count fits its signature and that each argument's type known before evaluation (a literal's, or a nested call's return type) can match the parameter, and refuses a tree of more than `maxNodes` nodes. It returns the tree as `ExpressionNode`s for the evaluation. |
| Why | One-key objects are unambiguous only if every one of them is a form; wrapping the rare one-key object literal keeps multi-key tables readable as the doc writes them. Refusing fractional numbers keeps binary floats out (PHP and JavaScript round them differently). |
| Consequences | `{"Done": "closed"}` is a call of an unknown function `Done` and is refused with `unknown_function`. Field references are typed `any` until evaluation, so their types are checked then. |

### D-003 — An error is a code and the JSON path to the failing node

| | |
|---|---|
| Status | Accepted (agaia-5794) |
| Decision | Every refusal or failure is a `TransformError` with a code (`invalid_expression`, `unknown_function`, `arity_mismatch`, `type_mismatch`, `limit_exceeded`, `unknown_catalog_version`, `invalid_argument`, or a function's own code such as `division_by_zero`) and the JSON path to the failing node. The path follows the tree's JSON: an object key adds `.key` (no dot at the root; `["key"]` when the key is not a plain name), a list index adds `[n]`, so the field reference that is the second argument of a root `concat` is `concat[1].field`, and a literal argument is `concat[1]`. The path is empty for the expression as a whole (an unknown catalog version, a result over the size limit, a scalar root). |
| Why | A path into the tree the editor holds lets dry run and the editor point at the node; the same rule in both implementations lets the fixtures compare errors exactly. |
| Consequences | Callers turn a `TransformError` into a non-retryable step error; retrying the same expression on the same context fails the same way. |

### D-004 — A function has a typed signature, a null behaviour, a laziness flag and a cost weight

| | |
|---|---|
| Status | Accepted (agaia-5794) |
| Decision | A `FunctionDefinition` has a name, one type per parameter (`any`, `string`, `integer`, `decimal`, `number`, `boolean`, `null`, `date`, `datetime`, `list`, `object`, or several of them joined by a pipe; with `variadic` the last parameter repeats, `minArgs` makes trailing ones optional), a return type, a null behaviour (`propagate`: any null argument gives null and the function is not called; `handle`: the function receives the nulls), `lazy` (the function evaluates the arguments it needs, for `if`, `and`, `or`, `coalesce`, `map`, `filter`) and a cost weight for capacity estimation. Null passes every type check. The implementation gets a `FunctionCall`: argument values evaluated once on first use and checked against the parameter types, `FunctionCall::evaluateWith()` to evaluate an argument again with names added to the context (map's item), `FunctionCall::now()` from the context, `FunctionCall::charge()` for extra steps and `FunctionCall::error()` to fail at the call or at one argument. `date` and `datetime` take strings; checking their format is the function's (`invalid_date`). |
| Why | The signature is what both the validator and the editor's function picker read; one null rule per function keeps PHP's null and JavaScript's undefined from diverging. |
| Consequences | Group issues define functions only through `FunctionDefinition`; the evaluator owns argument evaluation, type checks and limits. |

### D-005 — The catalog is discovered by convention from the functions folder

| | |
|---|---|
| Status | Accepted (agaia-5794) |
| Decision | `TransformCatalog::discover()` loads every `core/libs/transform/functions/<Group>Functions.php`, each defining `Gaia\Libraries\Transform\Functions\<Group>Functions` implementing `FunctionGroup` (a lower-case group name and its definitions). A group name used twice, the name `core`, or a function defined twice is refused. `TransformCatalog::describe()` writes the catalog by group as `FunctionDefinition::describe()` does, and `tests/libraries/transform/TransformCatalogTest.php` asserts it equals `tests/fixtures/transform/catalog/<group>.json`, and that every group has a conformance file. |
| Why | Group issues (Logic, String, Date, List, ...) can land in any order without editing a shared registry, and the catalog files give the JavaScript library and the editor the same signatures and weights. |
| Consequences | A new group ships its class, its catalog file and its fixture file together. |

### D-006 — Conformance fixtures live in Gaia and both implementations run every file

| | |
|---|---|
| Status | Accepted (agaia-5794) |
| Decision | Fixtures are `tests/fixtures/transform/<group>.json`: `{"group", "description", "cases"}`, each case `{name, context, expression, catalogVersion, expect}` or `{..., error: {code, path}}`, plus optional `limits` (any of `maxNodes`, `maxSteps`, `maxListLength`, `maxOutputBytes`) replacing the defaults for that case so limits are tested with small inputs. `tests/libraries/transform/TransformConformanceTest.php` runs every case of every file it finds against the discovered catalog and compares results as canonical JSON (object keys sorted). `tests/fixtures/transform/core.json` covers literals, field references, validation errors and limits. In a context, a missing field is null, a list item is reached by its index (`tags.1`), `{"decimal": "1.25"}` is a decimal, a whole float is an integer and any other float is the decimal of its shortest form (`ContextValue`). |
| Why | One fixture home that both CI pipelines read is how a function proves it behaves the same in PHP and JavaScript (doc §6). |
| Consequences | A function ships only when both libraries pass its fixtures. |

### D-007 — Adding a function keeps the catalog version, changing one bumps it

| | |
|---|---|
| Status | Accepted (agaia-5794, doc §7) |
| Decision | `TransformCatalog::VERSION` (1) is the version new expressions are written against, recorded in `tests/fixtures/transform/catalog/version.json`. Adding a function keeps it; changing a function's signature or behaviour bumps it. `Evaluator::evaluate()` and `ExpressionValidator::validate()` take the version an expression was written against and refuse one not in `TransformCatalog::KNOWN_VERSIONS` with `unknown_catalog_version`. |
| Why | A pinned run must keep the behaviour it was written for (PP-015); an unknown version means the expression came from a newer server and cannot be evaluated safely. |
| Consequences | Bumping the version means keeping the old behaviour evaluable for the old version, or a new function name instead. |

### D-008 — Limits are configuration with the doc's defaults

| | |
|---|---|
| Status | Accepted (agaia-5794, doc §5, PP-013) |
| Decision | `TransformLimits` reads `config/transform.php` (`TRANSFORM_MAX_NODES`, `TRANSFORM_MAX_STEPS`, `TRANSFORM_MAX_LIST_LENGTH`, `TRANSFORM_MAX_OUTPUT_BYTES`); an unset or invalid value falls back to 500 nodes, 10,000 steps, 1,000 list items and 256 KB. Every evaluated node is a step, repeats included, and functions charge extra work. Every list a field or function yields is checked against the list cap, every string a function returns and the result as JSON (UTF-8 bytes, unescaped) against the output size. |
| Why | No loops or recursion plus these caps bound the time and memory of any evaluation. |
| Consequences | A limit passed is `limit_exceeded` at the node that passed it, or at the root for the result's size. |

### D-009 — Strings are code points, case mapping is the Unicode default, and nothing is a regex

| | |
|---|---|
| Status | Accepted (agaia-5796, doc §6) |
| Decision | The String group (`StringFunctions`) counts lengths and positions in Unicode code points (`mb_*` in PHP; the JavaScript library iterates code points, never UTF-16 units). `upper` and `lower` use the locale-independent full default case mapping (`ß` to `SS`, `İ` to `i` + U+0307, final sigma). `trim` removes the ECMAScript white space set. `replace`, `split`, `startsWith`, `endsWith` and `contains` match literally. `slugify` lower-cases ASCII letters only and turns every other run into one `-`, with no transliteration. Negative lengths or positions are `invalid_argument` (`TransformError::INVALID_ARGUMENT`); `replace`, `join`, `split` and `padStart` refuse a result over the limits before building it. The exact rules are the cases in `tests/fixtures/transform/strings.json`. |
| Why | PHP and JavaScript must give the same result (PP-011); code units, locale case mapping, Unicode transliteration tables and PCRE vs JavaScript regex all differ between them. |
| Consequences | Results are by code point, not grapheme: `truncate` may cut a combining mark from its letter. |

### D-010 — stripHtml and markdownToText are fixed subsets, not parsers

| | |
|---|---|
| Status | Accepted (agaia-5796, doc §4) |
| Decision | `stripHtml` (`HtmlText`) removes comments, `script`/`style` elements with their contents and tags, then decodes `&amp; &lt; &gt; &quot; &#39; &nbsp;` and numeric entities once, keeping white space. `markdownToText` (`MarkdownText`) handles, line by line, heading and list markers, inline code, images, links and `*`/`_` emphasis; everything else stays as written. The ordered rules are in each class's docblock and the cases in `tests/fixtures/transform/text.json`. |
| Why | An HTML5 or CommonMark parser behaves differently in PHP and in the browser; a short list of ordered rules can be repeated exactly in both. |
| Consequences | Input outside the subset (tables, block quotes, other entities) passes through unchanged; widening the subset changes behaviour and bumps the catalog version (D-007). Input whose patterns hit the PCRE backtrack or JIT limits fails as `limit_exceeded` rather than returning altered text; tag scans are possessive so a run of `<` without `>` stays linear. |

---

## Open questions

- The language's name (working name: transform expressions).
- Which reference functions need preloaded data beyond the link table and identities.
