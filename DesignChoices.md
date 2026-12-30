# Design choices

Living register of design decisions for the FC5 data-import work and the framework
changes it drove. Newest decisions keep their number forever; a superseded choice is
marked and points to its replacement. Format per global CLAUDE.md §10.

---

**Import via interface-as-schema (resource-API), not the atoms/links dump**
OK-01 · geldig · 2026-07-20 · herkomst: import-sessie, Ampersand #1673

A dataset is imported by driving the resource-API (`POST /resource/SESSION/1/<Interface>`)
with the nested document, so the INTERFACE maps every label to a relation and `Resource::put()`
creates the atoms/links. Rejected: hand-converting each file to the flat `atoms`/`links`
dump and uploading via `/admin/import` — that atom-pair approach does not scale to a corpus
and does not generalise. Rejected: extending the YAML/JSON file importer to be interface-guided
— unnecessary once we saw the resource-API already is.
Technisch: interface `"_SESSION";V[SESSION*Document]`, full CRUD; labels == data labels.

**Root concept `Document` per file**
OK-02 · geldig · 2026-07-20 · herkomst: import-sessie

One `Document` atom per source file. Rejected: rooting at `Land`, because a country recurs
across files (Albanië in AA/DIV/GF…); keying on Land would merge unrelated documents and lose
the document boundary. `Document` also leaves room to hang metadata (version, source) later.

**No recursive interface; unroll the requirement nesting to depth 5**
OK-03 · geldig · 2026-07-20 · herkomst: import-sessie

The `requirements` tree self-nests; modelled with a self-referential relation
`requirements[Eis*Eis]` and an interface unrolled to depth 5. Rejected: a self-referencing
(recursive REF) interface — unproven that the resource-API walks it, and unnecessary.
Verified corpus max depth = 4, so 5 covers all with margin (no leaf dropped).

**Thin, temporary normalizer for migration quirks**
OK-04 · geldig · 2026-07-20 · herkomst: import-sessie

A thin normalizer canonicalises known quirks (crop→crops, mixed `importBans.appliesTo`,
`requirement`/`group` wrappers, nulls) so every label matches an interface label. Treated as
migration defects to be fixed upstream; the normalizer is removable afterwards. Rejected: a
larger interface that swallows every raw variant — it would bake the defects into the model.

**Structural path-signature metric (not value-multiset)**
OK-05 · geldig · 2026-07-20 · herkomst: import-sessie

"100%" is measured by path signatures: each leaf's relation path from the root plus its value,
compared exactly against the reconstructed population (missing, mis-routed and extra all fail).
Rejected: value-only multiset counting — a leaf under the wrong relation would still "match".
The expected counter is cross-checked with a second implementation (Python vs JS).

**`Herkomst` and `Kop` as BIGALPHANUMERIC**
OK-06 · geldig · 2026-07-20 · herkomst: 406-sweep

`origin` (Herkomst) and `sourceHeadingPath` (Kop) carry strings up to ~940 chars; the default
OBJECT atom-id is capped at 254 ("Data entry is too long", 8 files). BIGALPHANUMERIC lifts the
cap. Evidence: the 406-sweep failed on exactly those 8 files; the change closed 94.82%→100%.

**Bulk import via deferred conjunct evaluation (B2)**
OK-07 · geldig · 2026-07-22 · herkomst: performance-analyse (O(n²) import)

Importing n records record-by-record is O(n²) because each transaction's `close()` re-evaluates
the affected conjuncts with a full-population SQL query. B2 keeps the record-by-record load
(bounded memory: each POST is its own request/transaction, so `atomCache` stays per-document)
but **defers conjunct evaluation**: each commit skips the invariant check, and one final pass
(`GET /admin/ruleengine/evaluate/all`) validates the whole result once → O(n).

Rejected alternatives (see the import-perf comparison):
- **A1** (all documents in one request/transaction) — makes large files impossible (whole
  payload in memory). Previously rejected for the same reason; still holds.
- **A2 / A3 / B1** (one giant transaction, streaming input) — trade the conjunct O(n²) for a
  *second* O(n²): the in-memory `atomCache` (`Concept::atomExists` scans it with `in_array`,
  cleared only at commit) grows to O(n), and the MariaDB transaction holds O(n) undo/locks.
  Elegant but not actually linear for large files without a separate atomCache fix.
- **E1** (batches of B per transaction) — O(n²/B); a tunable stopgap, not linear.

Afweging: B2 gives up all-or-nothing atomicity *during* the bulk load — data is committed
durably before the final validation, so a failing invariant leaves committed data, reported as
violations rather than rolled back. Acceptable for a controlled bulk import; documented.
Technisch: `?defer=true` on the resource-POST (read in `ResourceController`) → a defer branch in
`Transaction::close()` that commits without evaluating conjuncts and without persisting their
(unevaluated) cache; the caller runs `evaluate/all` once at the end.

**Incremental invariant maintenance (C1) — separate epic on the backlog**
OK-08 · vervangen door OK-19 · 2026-07-22 · herkomst: performance-analyse, Ampersand #1675

The principled root-cause fix — evaluate each conjunct incrementally over the delta, not the
full population (DBSP-style IVM) — is scoped as a separate compiler+runtime epic
(AmpersandTarski/Ampersand #1675, subsumes #535). Out of scope for the import work; B2 is the
pragmatic interim.

**The runtime keeps the violation cache up to date from the touched pairs when a setting asks for it, and evaluates in full otherwise**
OK-19 · geldig · 2026-09-29 · herkomst: Ampersand #1684 (phase 4), PR #449; measurements in Ampersand DC-12 and DC-14

The setting `transactions.deltaConjunctMaintenance` has three values, `off`, `shadow` and `on`,
and `off` is the default. Under `on`, a conjunct for which the compiler emitted candidate queries
has its rows in the violation cache recomputed only for the candidates that the pairs touched in
the transaction yield; every other conjunct is evaluated in full. Under `shadow` both routes run
and the full evaluation is authoritative. A value outside the three stops the application at boot
with a message that names the setting.

Overwegingen:

1. The purpose is a transaction close whose cost follows the size of the change instead of the
   size of the database. The compiler side of this lives in Ampersand #1684 and the epic of
   OK-08 (#1675); this choice is the runtime side.

2. The default is `off` because the delta route does not win yet at today's population sizes.
   A close on FC5 takes 4.2 ms (median) with the delta route and 3.1 ms without; on RAP it takes
   47.0 ms against 40.4 ms (Ampersand DC-12 and DC-14). The gain has to come from database growth,
   and the cost gate of Ampersand #1692 is meant to choose per conjunct.

3. Correctness never depends on the delta route. A conjunct touched via a concept, a relation
   that underwent a bulk mutation, and a relation without a candidate query keep full evaluation.
   In the FC5 shadow run of 1 142 replayed transactions the two routes gave the same result every
   time.

4. The touched pairs reach the delta tables only inside an open database transaction. A write in
   autocommit mode, such as the session's `lastAccess`, is committed at once, and its row would
   outlive the request.

5. The clean-conjunct check of `transactions.skipCleanConjuncts` (#443) and the delta route share
   one helper: a conjunct evaluated in this transaction with no mutation afterwards needs neither
   evaluation nor delta maintenance.

6. Rejected: a boolean setting. The shadow mode is how a production run shows that both routes
   agree before anyone relies on the delta route, and a boolean leaves no room for it. Rejected:
   treating every value other than `off` as switched on; a YAML `false` or a typo would then
   switch the feature on without anyone noticing.

Impact op de specificatie: none. A model gains and loses nothing. The candidate queries come from
the compiler, and with a compiler that emits none (every release up to and including v5.9.7) the
setting is a no-op.

Impact in productie: with the default a prototype behaves as in v2.10.0: nothing is recorded in
delta tables and the evaluation loop is unchanged. Under `on` or `shadow` the database needs the
delta tables that a delta-capable compiler writes into `database.sql`. A production database
installed before such a compiler lacks them, so switching the setting on there requires a
migration of those tables.

Technisch: the routes are in `Transaction::evaluateAffectedConjunctsWithDelta()` and
`Transaction::isSkippableCleanConjunct()`, the maintenance itself in `Conjunct::deltaMaintain()`,
the recording of touched pairs in `MysqlDB`, and the check on the value in
`backend/bootstrap/framework.php`. The regression projects `delta-conjunct-maintenance` and
`skip-clean-conjuncts` guard the three values.

**Import-bootstrap mode: a locked import screen with a one-time check**
OK-09 · geldig · 2026-08-14 · herkomst: gebruikerswens, voortbouwend op B2 (OK-07)

A prototype configured with `global.importMode` (set by the compiler's defer flag) boots
**locked** into the import screen. Uploads commit with deferred conjunct evaluation (OK-07), so
data loads across many files through inconsistent intermediate states. A "Start checking" action
evaluates all invariants once: **green** unlocks the app permanently (from then on every
transaction checks invariants as usual, so they stay satisfied); **red** keeps it locked with a
message that the application cannot start while invariants are violated. The user may resolve red
by importing more data and checking again.

The lock is enforced **server-side** by a middleware (423 on every request except the
import/check/session endpoints), not only in the UI, so the application's functionality is
genuinely unreachable until the check passes.

Rejected: a UI-only lock (hiding the navigation) — bypassable through the API. Rejected: treating
the import endpoint itself as the whole mechanism — the lock is a product-level phase, not a
per-request flag. The unlock is a flag file on the data volume: it survives restarts and is
one-way (once unlocked, the bootstrap phase is over).

Technisch: setting `global.importMode`; `AmpersandApp::isImportLocked()`; `ImportLockMiddleware`;
`POST /admin/importmode/check` (`ImportModeController`); nav-response fields `importMode` /
`appLocked`. The setting can also be enabled from the environment (`AMPERSAND_IMPORT_MODE`),
which complements — and reduces the dependency on — the compiler `--defer` flag (a separate
Ampersand change). A (re)install re-locks (`relockImportMode`), so a fresh database is checked
again before it unlocks. Verified end-to-end (test/projects/import-bootstrap).

In the frontend, `ImportModeService` mirrors the server-side lock. While the app is locked,
every navigation lands on the import screen, the navigation menu stays hidden, and the import
screen carries the "Start checking" action with the violations of a red check shown inline.
The service watches router events instead of a per-route `canActivate` guard: the generated
routes come from the compiler, so the framework has no place to attach a guard to them, while
router events cover every route uniformly. The regression spec
(`test/projects/import-bootstrap/e2e/`) drives the red→green scenario through the real UI.

**sortByAndHide: the hidden sort column is dropped by a generated constant *ngIf**
OK-12 · geldig · 2026-08-25 · herkomst: gebruikerswens (variant op sortBy)

The `BOX<TABLE sortByAndHide="<column>">` annotation sorts the rows on the named column
while that column is absent from the rendered table. The annotation reaches the template
without compiler changes (the compiler passes every BOX-header key/value generically).
StringTemplate has no string comparison, so the template does not drop the column itself:
every `<th>`/`<td>` carries an Angular `*ngIf` that compares two compile-time literals
(`$any('<columnName>') !== '<sortByAndHide>'`), and Angular leaves the one constant-false
column out of the DOM. The `$any()` keeps strict template type checking from rejecting a
comparison of two distinct literals as unintentional (TS2367). The backend delivers `_sortValues_` on the strength of `sortByAndHide`
alone (`BoxHeader::isSortable()`), so the annotation works without `sortable`.

Rejected: hiding at the component level (app-box-table) — the header and row cells arrive
as projected templates, so the component has no handle on which cell belongs to which
column. Rejected: filtering the column out in StringTemplate — the template language
cannot compare strings, and teaching the compiler a special-cased attribute would breach
the generic key/value contract. Rejected: `BOX<NOVIEW>` on the sub-interface — that hides
the field but leaves nothing to sort on in the table template.

Technisch: `frontend/src/app/generated/.templates/Box-TABLE.html` (the sortBy binding and
the per-cell `*ngIf`), `backend/src/Ampersand/Interfacing/BoxHeader.php` (isSortable),
docs in `docs/reference-material/built-in-box-templates.md`, regression in
`test/projects/box-annotations` (API sort values + rendered component HTML). The hidden
column's values still travel to the browser: presentation, not access control.

**A regression project can declare a failure it understands as "known red"**
OK-13 · geldig · 2026-08-30 · herkomst: regressiesuite, issue #415

A project in `test/projects/` may state `known_fail="<issue>: <reason>"` in its
`regression.conf`. The runner then reports a failing run of that project as "known red"
instead of FAIL, does not let it fail the suite, and reports "no longer failing" the moment
the project passes, so the declaration gets removed. The report keeps showing every known
red with its reason.

Rejected: leaving the project FAIL — a suite that is always red trains its readers to
ignore red, and the exit code of `run-regression.sh all` stops meaning anything. Rejected:
removing or shrinking the project (ifc45) until it installs — the model exists to reach the
scale at which the compiler's broad-table layout breaks (#415); shrinking it hides exactly
that. Rejected: skipping the project silently — the limit must stay visible in every report.

Technisch: `known_fail_of()` and return code 3 in `test/run-regression.sh`; the report line
counts "known red" separately from "failed". First use: `test/projects/ifc45/regression.conf`.

**A service key in a request header lifts the production-mode gate for a machine**
OK-14 · geldig · 2026-09-10 · herkomst: uitrolstraat VoedselVeurElkaar (twee ongewilde herinstallaties op 9 september)

The production-mode gate of `AbstractController::preventProductionMode()` lets a request
through when it carries the value of `global.serviceKey` (environment variable
`AMPERSAND_SERVICE_KEY`) in the `X-Ampersand-Service-Key` header. Every endpoint behind that
gate — the installer, the population exporter, the reports and the test login — is reachable
for a machine that holds the key, while it stays closed for every other request. The decision
lives in one place, `Ampersand\Misc\ServiceKey::productionGuardApplies()`, which the guard
consults with the settings object and `$_SERVER`.

Overwegingen:

1. The purpose is a deployment pipeline that migrates the population when the model changes:
   it calls the exporter and the installer itself. Before this choice an administrator had to
   pick between a pipeline that works (`AMPERSAND_PRODUCTION_MODE` off, and one stray GET on
   `/api/v1/admin/installer` wipes the database) and an application that is protected (the
   production mode on, and the pipeline broken).

2. The mechanism fails closed, which is what makes it safe to add. Without a configured key —
   the default `null` — production mode refuses every request to these endpoints, exactly as
   before; an empty or whitespace-only key counts as no key. A prototype that never sets the
   variable therefore cannot behave differently than it did.

3. The key travels in a request header, not in a query parameter, because the URL of a request
   is written down in the access log of the web server, in the framework's own log records
   (the WebProcessor adds `url` to every record), in the browser history and in the referrer of
   a next request. An application-specific header name is used rather than `Authorization`,
   which belongs to the session of a user and which some Apache configurations strip before PHP
   sees it. Rejected: a query parameter, for the reasons above. Rejected: an allowlist of client
   IP addresses — it identifies a network location instead of a caller and breaks the moment the
   pipeline moves.

4. The comparison runs over the SHA-256 digests of both values with `hash_equals`, so it takes
   the same time for every wrong key and reveals the length of the configured key no more than
   its content. Rejected: `==`, which returns as soon as two characters differ.

5. The key is kept out of every rendering of the system's state: `Settings::set()` masks it in
   the debug log (as it now masks `mysql.dbPass`), the refusal message names no reason at all,
   and the guard passes the settings object and `$_SERVER` rather than the key itself, so a
   stack trace shows `Object(Ampersand\Misc\Settings)` and `Array`. Rejected: a refusal message
   that distinguishes "no key configured" from "wrong key" — it would tell a caller whether
   guessing is worth the effort.

6. The gate is lifted in one place instead of five. Rejected: a check per endpoint, which would
   let the five call sites drift apart, and would leave a sixth endpoint added later unprotected
   or unreachable by accident.

7. The key lifts the production-mode gate and nothing else. The role check
   (`requireAdminRole()`, `rbac.adminRoles`) runs after it and stays in force, and so does the
   `inProductionMode()` check that hides the OpenAPI specification and the administrative menu
   items from the frontend. Rejected: a key that also grants the admin role — that would make
   one environment variable the whole of the access control.

Impact op de specificatie: none. The mechanism is framework runtime; the Ampersand model, the
generated code and the contract with the compiler are untouched.

Impact in productie: an existing deployment that sets no `AMPERSAND_SERVICE_KEY` keeps the
behaviour it has today. A deployment that sets one accepts machine access to its administrative
endpoints, including the installer, which drops and rebuilds the database, and including the
test login, which logs a caller in as any account. The key is therefore as sensitive as the
database password: one key per deployment, stored in the secret store of the platform, rotated
by changing the variable and restarting the container.

**BOX<FACETS> reads the technical type of every facet from interfaces.json and concepts.json in the browser**
OK-15 · geldig · 2026-09-28 · herkomst: gebruikerswens (meekijken op de Artefactenkaart, een Ampersand-applicatie die de artefacten van een reeks projecten en hun samenhang bijhoudt)

`BOX<FACETS>` is a `BOX<TABLE>` with a facet panel. The panel knows every box item's target
concept from `interfaces.json` and that concept's technical type (TType, the `TYPE` of its
`REPRESENT`) from `concepts.json`; both files are compiler output, and the build serves both
under `/assets/`. The TType decides the kind of facet: a value list,
a text field, a range or a date tree, and PASSWORD, the binary types and TYPEOFONE are never a
facet. An OBJECT item with a box of its own carries the items of that box as child facets,
recursively. Filtering and counting happen in the browser, over the rows the interface delivers,
in `facet-engine.ts`.

Overwegingen:

1. The purpose is an overview that a reader narrows down instead of reading whole: the
   Artefactenkaart shows every issue, document and choice at once. A facet
   that fits its type (years for a date, a range for a measure, a text field for prose) is what
   makes the narrowing usable.

2. The compiler hands a box template only the name, label, rendered contents and univalence of
   each box item (`SubObjAttr` in `GenAngularFrontend.hs` of Ampersand v5.9.7), and nothing
   about the items inside an item's own box. The recursion therefore needs the whole interface
   tree, and `interfaces.json` carries it. The frontend already loads that file at start-up
   (`APP_INITIALIZER`); `concepts.json` is one more asset glob in `angular.json` and is loaded on
   first use.

3. Rejected for now: a compiler change that passes the TType of each item to the template. It
   gives the first level only, so the recursion would still need `interfaces.json`; and it puts
   a compiler release, a new compiler image and a framework release between the change and any
   project. It remains a proposal, together with writing the TType straight into
   `interfaces.json`, which would make `concepts.json` unnecessary.

4. Rejected: inferring the type from the values alone. A date and a text that looks like a date
   are indistinguishable, and so are an ALPHANUMERIC and a BIGALPHANUMERIC. The inference stays
   as the fallback for a build without `concepts.json`.

5. The kind of facet also depends on the data, with fixed thresholds in `facet-engine.ts`: a
   number with more than 12 distinct values becomes a range, and an ALPHANUMERIC or OBJECT
   item with more than 40 values that cover at least 80% of the rows becomes a text field,
   because a list that long no longer narrows anything down. The identity item (`I`) is
   always a text field: its value is the row itself. Child facets stop four levels deep,
   which also ends a recursive interface reference. The singleton concept `ONE`, which
   `concepts.json` types as OBJECT, is recognised by its name. These values follow from the
   test model and the Artefactenkaart; an annotation to change them is not needed yet.

6. Rejected: filtering on the server. The interface already delivers every row with every
   column, so the browser has what it needs; one filter step over 5 000 rows and 10 facets took
   about 7 ms (Jest, 2026-09-28; the test "evaluates 5 000 rows and 10 facets" in
   `facet-engine.spec.ts` measures it again). A server-side filter would need a new API. It becomes
   worthwhile when an interface delivers far more rows than a browser holds comfortably.

7. The counts of a facet cover the rows that pass every other facet (values within a facet
   combine with or, facets with and). Rejected: counting over the filtered rows, which drops the
   alternatives of the facet the user just chose from and makes a second choice impossible.

8. The selection lives in the query string (`f.<label path>`, `q` for the search), so a view
   can be bookmarked and sent. Labels keep the URL readable; a label with a period appears by
   its item name. A nested FACETS box prefixes its item name and the atom of the enclosing
   row, so the same box in two rows of a table keeps two selections. The form of a value
   decides how it filters (`~text` a text field, `min..max` on a number a range, anything
   else chosen values), so a bookmark keeps its meaning when the data changes and a facet
   turns from a value list into a text field or a range, or back.

Impact op de specificatie: none. A model uses `BOX<FACETS>` where it used `BOX<TABLE>`; the
concepts, relations, rules and the compiler contract stay as they are. The kind of facet follows
the `REPRESENT` of each concept, so a model that stores dates as ALPHANUMERIC gets a value list
for them instead of a date tree.

Impact in productie: a project picks FACETS up with the next framework release and a rebuild.
Its Dockerfile needs no change: the `ng build` in the project image reads `angular.json` from the
framework and copies `concepts.json` along. From then on `concepts.json` is readable without a
login in every project on this version, also in one without FACETS, just as `interfaces.json`
is today. It names concept tables and their columns; `interfaces.json` already carries the same
names in the SQL of every interface, so no information becomes public that was not. The browser loads `concepts.json` once, on the first
FACETS box it opens; for the Artefactenkaart that file is 105 kB, next to 2 MB of
`interfaces.json`.

Technisch: `frontend/src/app/generated/.templates/Box-FACETS.html`,
`frontend/src/app/shared/box-components/box-facets/` (component, `facet-engine.ts` with its unit
tests), `InterfacesJsonService.conceptTypes()`, the `concepts.json` glob in
`frontend/angular.json`, regression in `test/projects/box-facets`.

**BOX<FACETS> takes the box items as table columns and names its facets in the box header**
OK-16 · geldig · 2026-09-28 · herkomst: gebruikerswens, OK-15

The box items of `BOX<FACETS>` are the table columns, as in `BOX<TABLE>`. Two header
annotations choose the facets: `facets="A, B, A.C"` names the facet items in their order, where
`A.C` is item `C` inside the box of item `A`, and `facetOnly="D"` names items that are a facet
but no column. Without `facets` every item is a facet. Every TABLE annotation works unchanged.

Overwegingen:

1. The purpose is a syntax that reads like the templates a modeller already knows. The facet
   list refers to box items by label, as `sortBy` and `sortByAndHide` do, and the annotations
   use the generic header key/values, so the compiler needs no change.

2. The box items stay the columns because the table needs them anyway, and a facet on an item
   uses the same data the column shows. Rejected: prescribed box items as in `FILTEREDDROPDOWN`
   (`"facets" : …, "list" : …`), which would spell every item twice and break the column
   annotations of TABLE.

3. The header grammar allows only `key` or `key="string"` (`pTemplateKeyValue` in the Ampersand
   parser), so a list is a comma-separated string. Rejected: repeating a key
   (`facet="A" facet="B"`), which the parser accepts but no other template does.

4. `facetOnly` hides a column at runtime (`showColumn()` on the component), because
   StringTemplate cannot compare strings and a list cannot become a set of constant `*ngIf`
   literals the way `sortByAndHide` does for a single name.

Impact op de specificatie: an interface gains the two annotations where it wants fewer facets
than columns or a facet without a column. Items that should be a facet but not a column need to
be in the box; there is no facet on an expression outside it. A label that contains a comma or
a period cannot be named in `facets` or `facetOnly`; such an item is still a facet when
`facets` is absent.

Impact in productie: none beyond OK-15.

**The table of BOX<FACETS> keeps all rows as its data and shows the rows that pass the facets**
OK-17 · geldig · 2026-09-28 · herkomst: merge-gate van OK-15 (correctheidswachter)

The `app-box-table` inside a FACETS box receives all rows of the box as `data` and the rows
that pass the facets as `shownRows`, a new optional input of `BoxTableComponent`. Emptiness,
create and delete therefore work on all rows, as in `BOX<TABLE>`. A row created through the
table stays visible until the selection changes. The panel recounts whenever the number of
rows changes and after every patch (`patched`), because an edit merges into the rows in place.

Overwegingen:

1. The purpose is that every TABLE annotation keeps its meaning inside FACETS. With the
   filtered rows as `data`, `hideOnNoRecords` hid the table as soon as the facets left no
   row, and a UNI box whose only row was filtered away offered a Create button; both follow
   from `isEmpty()` in `BaseBoxComponent`, which counts `data`.

2. With all rows as `data`, `deleteItem` removes the row from the rows of the box itself, so
   the panel needs no bookkeeping of its own. Rejected: taking a deletion from the filtered
   rows and repeating it on the source, which the first version did; it leaned on the
   internal splice of `deleteItem`.

3. A created row stays visible because the user would otherwise see nothing happen after
   Create: the new row has no values yet and passes almost no facet. A row counts as created
   when it appears in front of every known row, which is where `createItem` puts it in a
   list, and when it replaces the empty value of a UNI box. A set of rows that shares no row
   with the known ones is a new load and keeps nothing visible. Rows that a sync appends
   follow the facets; a sync that returns the rows of a nested box in a new order can put a
   row in front, and that row then also stays visible until the selection changes. Rejected:
   pinning every row that was not visible before, which brought back every row the
   selection hid.

4. Rejected: comparing the rows at every change detection to notice an edit. That costs a
   walk over all rows and facets many times per second; the `patched` event of the interface
   marks the moment exactly.

Impact op de specificatie: none. The interfaces and the model stay as they are.

Impact in productie: `BoxTableComponent` has one more input; a `BOX<TABLE>` does not set it
and behaves as before. The regression suite runs over all projects to confirm that.

Technisch: `shownRows` in `box-table.component.{ts,html}`, `[data]` and `[shownRows]` in
`Box-FACETS.html`, `ngDoCheck` and `sourceChanged()` in `box-facets.component.ts`, unit
tests in `box-facets.component.spec.ts`.

**A modeller chooses the kind of a facet with facetKind, where the technical type does not fit the data**
OK-18 · geldig · 2026-09-28 · herkomst: voorstel van de bouwer bij PR #464 (akkoord van Stef, 28 september 2026)

`BOX<FACETS facetKind="Date=date, Size=range">` gives an item the kind of facet it names
(`list`, `text`, `range` or `date`) instead of the kind its technical type and its data give.
Under `date`, a text that starts with a date counts under that date, and a text without one
counts as *(empty)*. Under `range`, a text that is a number counts as that number.

Overwegingen:

1. The purpose is a usable facet for data that the model types more loosely than it is. The
   Artefactenkaart keeps its dates as ALPHANUMERIC, because 13 of its 1 859 dates carry a
   remark ("2026-08-10, herzien 2026-09-17") that a DATE column refuses; as a value list those
   dates give one line per day.

2. The annotation lives in the box header, next to `facets` and `facetOnly`, so it needs no
   compiler change. Rejected: an annotation per box item, which the Ampersand grammar does not
   have (a box item carries no key/value pairs); it would need a parser change and a compiler
   release.

3. Rejected: changing the thresholds of OK-15 (12 numbers, 40 values) per box. A threshold
   moves the boundary for every item at once; the kind per item says what the modeller means.

4. The structural answer remains a correct `REPRESENT`: the documentation says to prefer it, and
   `facetKind` is for data that does not allow it yet.

Impact op de specificatie: an interface gains `facetKind` where an item's type does not fit its
data. The model itself does not change.

Impact in productie: none beyond OK-15. A name in `facetKind` that matches no item, or a kind
outside the four, leaves a warning in the browser console and changes nothing. Without
`facetKind` the kinds stay as OK-15 describes, also for an item whose type is unknown: only a
whole date or a JSON number makes such an item a date tree or a number facet.

Technisch: `chosenKinds()` in `facet-engine.ts`, the `facetKind` input of `BoxFacetsComponent`,
`Box-FACETS.html`, and the interface `TicketsReported` in `test/projects/box-facets`.

---

**A FORM shows the fields a record has, and the fields the user may fill**
OK-20 · geldig · 2026-09-29 · herkomst: interview met Stef over de Artefactenkaart (29 september 2026), tak ux-intenties, besluit Stef, 22 oktober 2026

A FORM leaves out a field that is empty and that the user cannot fill (no `C` or `U` in its
CRUD). A group, a FORM box on `I` inside a FORM, is left out when all of its fields are empty
and none of them may be filled. While the CRUD of a field is unknown, an empty field appears.
The annotation `showOnNoRecords` on a group shows it while empty, `showSubOnNoRecords` on a
FORM shows every field, and `hideSubOnNoRecords` also hides an empty field the user may edit.
Groups sit side by side while the width allows.

Overwegingen:

1. The purpose is a detail screen that shows what a record has. On the Artefactenkaart, the
   screen of requirement R01 listed 27 labels, 18 of them without a value.

2. Stef put it this way in the interview: "Ik denk dat een lege groep by default er niet staat.
   Maar misschien heeft het zin een lege groep te tekenen. Dat vereist dan een annotatie in de
   interface." An empty group can carry information, such as a requirement that no rule or
   interface mentions yet; `showOnNoRecords` is for that case.

3. A field the user may fill stays visible while empty, because otherwise the value cannot be
   entered through that screen. Editability decides, and the data alone does not.

4. The compiler gives a box template the name, label and contents of each field, but not its
   CRUD or multiplicity. The FORM reads them from `interfaces.json` in the browser, as BOX<FACETS>
   does (OK-15). Rejected: a compiler change that passes CRUD and UNI per field into the
   template; it needs a compiler release for something the browser already has.

5. Rejected: keeping every field by default and asking the modeler for `hideSubOnNoRecords` on
   every box. That is an obligation on every interface, and the Ampersand design considerations
   accept an obligation only when it is a necessity.

6. Rejected: hiding empty fields with CSS (`:has()` on an empty value). CSS does not know
   whether the user may edit a field, so it would also hide a field the user must fill.

7. Each field has a kind that a subtle style follows: group, meta (a UNI field with a short
   value), content (a UNI field with a long value) and related (a field with several values).
   The kinds come from the model without annotation: the multiplicity and the length of a field
   decide its kind. Stef named three kinds of blocks in the interview (meta-information, content,
   related information); the modeler arranges the blocks, and the style follows the kind.

Impact op de specificatie: a modeler groups fields that belong together in a FORM box on `I`
and adds `showOnNoRecords` where an empty group tells the user something. Existing interfaces
need no change.

Impact in productie: every FORM without annotation shows fewer rows than before, namely only
those with a value or with edit rights. An interface that relied on seeing an empty read-only
field gets `showSubOnNoRecords`. The regression projects measure the new default.

Technisch: `BoxFormComponent.showField()`, `fieldKind()` and `showsNothing()`,
`InterfacesJsonService.fieldMetas()`, `Box-FORM.html`, and `box-form.component.spec.ts`.

---

**A screen on one item carries that item as its title**
OK-21 · geldig · 2026-09-29 · herkomst: UX-verkenning van de Artefactenkaart (29 september 2026), tak ux-intenties, besluit Stef, 30 september 2026

The heading of an interface on `I[Concept]` is the label of the item it shows, with the label of
the interface small above it. A session interface and a list keep the interface label as heading.

Overwegingen:

1. The purpose is a page that names what the user looks at: "R01 Leerbaarheid" rather than "Eis".

2. The label comes from the VIEW of the concept, which the modeler already defines for links and
   dropdowns, so the title costs no annotation.

3. The identity field (`"Eis" : I`) repeats the title; a modeler may leave it out of a detail
   interface.

Impact op de specificatie: none required.

Impact in productie: `component.html` renders `app-interface-heading`, which keeps an `h3` with
the interface label, so a test that looks for the interface label still finds it.

Technisch: `InterfaceHeadingComponent` and `component.html`.

---

**BOX<FACETS> drops a column whose value the panel already tells, and has one search field**
OK-22 · geldig · 2026-09-29 · herkomst: interview met Stef over de Artefactenkaart (29 september 2026), tak ux-intenties, besluit Stef, 30 september 2026

A column leaves the table while at least two rows pass, the item has a value-list or date facet,
every passing row has the same value (or none), and the user cannot edit the item. The facet
shows that value checked. The panel shows no text facet on an item of the box itself, because
the search field searches every value of a row.

Overwegingen:

1. The purpose is room for the columns that differ. Stef: "Ik zou wel willen dat een kolom
   waarin voorspelbaar 0 of 1 waarden in voorkomen, niet wordt getoond om ruimte te besparen."
   After choosing Patents, the column Project repeats "Patents" in every row.

2. Stef also asked for the value to stay visible: "wel een vinkje in open". The facet shows it
   checked, also when no one chose it.

3. Searching for gaps with the facet *(empty)* seemed to conflict with the rule. It does not:
   the facet still shows *(empty)*, and a column the user must fill is editable and stays.
   Rejected: a setting per box, which Stef suggested as a fallback; the two conditions make it
   unnecessary.

4. With one passing row every column is constant; the rule then keeps all columns, since a
   single row is read as a record.

5. Stef found two search fields confusing. The search field searches every value of a row,
   the identity item included (`rowText()` in `facet-engine.ts`), so a text facet on an item
   of the box adds nothing. A text facet on a child item filters a different thing and stays.

Impact op de specificatie: none.

Impact in productie: the table of a faceted list shows fewer columns while a selection fixes
their value; the URL and the counts do not change.

Technisch: `BoxFacetsComponent.findConstantColumns()`, `showColumn()`, `isImplied()` and
`showsFacet()`, and six cases in `box-facets.component.spec.ts`.

---

**A column of BOX<FACETS> named after its target concept is headed by the specialization all its shown rows share**
OK-29 · geldig · 2026-10-23 · herkomst: interview met Stef over de Artefactenkaart (1 oktober 2026: "Omdat ik Claim heb geselecteerd, staan er in de kolom Artefact alleen maar claims. Ik zou het zo aardig vinden als in zulke gevallen de kolomnaam ook 'Claim' zou zijn, omdat Claim ISA Artefact."), AmpersandTarski/Ampersand#1702, besluit Stef, 23 oktober 2026

When the label of a column is the name of its target concept, and every atom in that column over
the passing rows belongs to a specialization of that concept, the header names the most specific
specialization they all share. Otherwise the header is the label of the modeler. For such a column
of BOX<FACETS> the backend gives each atom the specializations it belongs to, the most specific first, as
`_concepts_` in the JSON of the resource.

Overwegingen:

1. The purpose is a header that says what the rows are. After choosing the facet Type = Claim in
   the list Werkvoorraad of the Artefactenkaart, every row was a claim under the header Artefact.

2. The frontend receives an atom as `_id_`, `_label_` and `_path_`, which do not say its concept.
   A facet value is no source either: "Claim" in the facet Type is a value of the application's
   own relation, which only happens to equal the name of the concept.

3. The backend asks the population of each specialization the way `getAllAtomObjects()` does,
   which covers one wide table, the tables of a `MULTITABLE` hierarchy and the `allAtomsQuery` of
   a union concept alike. Rejected: reading the specialization columns of `conceptTable` in
   `concepts.json`, which was the plan in Ampersand#1702 before v2.18.0; since that release an atom
   of a `MULTITABLE` hierarchy has its specializations in other tables, and a union concept has no
   table at all.

4. The backend lists every specialization of an atom, and the frontend picks the most specific one
   that all atoms share. Rejected: sending only the most specific concept of each atom. Claims
   among which one is also a MainClaim would then differ, and the header would stay Artefact,
   while Claim holds for every row.

5. The list is ordered on the number of generalizations, so a concept comes before each of its
   generalizations. An atom in two unrelated specializations with as many generalizations has
   them in the order of the model; when the shown rows share both, the header names the first,
   which is true of every row.

6. The cost is one query per specialization of the target concept per request, because each
   population is read once and kept as a set (`Concept::hasAtomId()`), whatever the number of
   rows. A list of 4 400 artefacts over 15 specializations took 119 ms with `_concepts_` and
   78 ms without (median of five reads). Only a column of BOX<FACETS> whose label is the name of
   a target concept with specializations pays it, because BOX<FACETS> is the only box that uses
   the list; a detail screen, a TABLE or any other field gets the JSON it got before. Rejected:
   checking each atom with `atomExists()`, which scans a list per call and makes a long list
   quadratic; and giving `_concepts_` to every field named after its concept, which would make
   every detail screen of an artefact read the populations of all specializations.

7. The header changes only in a column named after its concept. A label of the modeler's own,
   such as "Is about", says something the concept does not, and stays.

Impact op de specificatie: none. A modeler who wants the header to follow the rows names the
column after its target concept, as is usual for the identity column.

Impact in productie: in a faceted list over a hierarchy, the header of the identity column reads
the specialization while the facets leave only atoms of it. The JSON of such a field carries
`_concepts_`; a field of a concept without specializations is unchanged.

Technisch: `Concept::hasAtomId()`, `specializationsHolding()` and `forgetPopulations()`,
`InterfaceExprObject::namedAfterSpecializedTarget()` and `$isFacetsColumn`, `BoxHeader::getType()`,
`BoxFacetsComponent.columnConcept()` and
`findSharedConcepts()`, `sharedConcept()` in `facet-engine.ts` with five cases in
`facet-engine.spec.ts`, `Box-FACETS.html`, and the regression project
`test/projects/specialization-header`.

---

**The content follows the width of the window, and the menu folds below 1200 pixels**
OK-23 · geldig · 2026-09-29 · herkomst: snapshots van de Artefactenkaart op 2560×1440 en 1080×1920 (29 september 2026), tak ux-intenties, besluit Stef, 30 september 2026

The content column has no fixed width. Below 1200 pixels the menu is a drawer that the
hamburger opens. The New menu lists no API interface.

Overwegingen:

1. The purpose is a prototype that uses a wide screen and fits a portrait screen. At 2560 pixels
   the content stood at 1504 pixels with about 365 pixels empty on each side; at 1080 pixels
   wide the menu kept 300 pixels, and a table of 774 pixels got about 430.

2. Rejected: a media query on orientation. A narrow window on a landscape screen has the same
   problem as a portrait screen; the width decides.

3. An API such as `API NieuwEis : I[Eis] CRuD` serves programs. On the Artefactenkaart, such APIs
   put 24 "New …" items above the 37 lists a person uses.

Impact op de specificatie: none.

Impact in productie: on screens between 992 and 1199 pixels wide the menu is now a drawer; above
1960 pixels the content is wider than before.

Technisch: `_responsive.scss`, `_menu.scss`, `_topbar.scss`, `LayoutService.isDesktop()` and
`AngularJSApp::getMenuItems()`.

---

**BOX<MARKUP> and app-atomic-markup show a text formatted in its markup language**
OK-24 · geldig · 2026-09-29 · herkomst: gebruikerswens (Stef, bij het lezen van de Artefactenkaart), AmpersandTarski/Ampersand#1700

`app-atomic-markup` shows a text in one of four formats: `MARKDOWN`, `GFM` (GitHub-flavoured
Markdown), `HTML` or `TEXT`; an unknown format name gives `TEXT` and one console warning. Two
templates use it. `BOX <MARKUP MARKDOWN> [ "text" : explanation ]` sits on the object that owns
the texts and formats every item of the box; `formatFrom="fmt"` takes the format per row from the
item `fmt`, which itself shows nothing. A project's own `Concept-<name>.html` formats every text
of one concept, in every interface. Where the field has update rights and holds one text in
`MARKDOWN` or `GFM`, the field is the editor of OK-35; otherwise, with update rights, it is the
text area. Markdown is rendered in the browser by `marked`. In the reading mode all HTML reaches
the page through Angular's sanitiser, and a Markdown link or image first passes the URL filter of
OK-35; the editor of OK-35 builds its part of the page itself.

Overwegingen:

1. The purpose is that a reader sees the formatting an author wrote. The Artefactenkaart showed
   `**Why:**` where the author meant **Why:**: of its 3 306 texts, 772 contain backticks, 163
   a double asterisk (160 a closed `**bold**` pair) and 63 a Markdown link (measured in its database on 2026-09-29).

2. Stef proposed `<MARKUP MARKDOWN>` on the text itself. Ampersand v5.9.7 does not allow that
   without a compiler change, measured on the test model: a box item takes a view name and no
   keys, and both a `BOX` and a `VIEW` on a text concept make it an `OBJECT`, which the type
   checker refuses next to its `REPRESENT` ("multiple representation types: OBJECT,
   BIGALPHANUMERIC"). The box therefore sits one level up, on the owner, where a box header
   carries keys, as `facets` does for FACETS (OK-16).

3. Rejected for now: a compiler change that allows a `VIEW` or `BOX` on a text concept, or keys on
   a box item. It gives the literal syntax, but puts a compiler release, a compiler image and a
   framework release between the change and any project, and the two routes here cover the need.

4. The dynamic format is an item of the box, named by `formatFrom`. Its expression is free, so the
   format can hang on the owner (`bodyFormat[Note*Format]`) or on the text itself
   (`body;textFormat` with `textFormat[Body*Format]`); a relation that starts at a text concept is
   accepted. Rejected: a reserved item label such as `format`, which would silently take a
   modeller's item of that name. Rejected: calling the key `format`, because its value names an
   item, not a format. StringTemplate cannot compare strings, so the component hides the format
   item at runtime, as FACETS hides its `facetOnly` columns.

5. The static format is a bare word in the header (`MARKDOWN`, `GFM`, `HTML`, `TEXT`): a name with
   a hyphen, such as `GITHUB-MARKDOWN`, is no single word for the parser and no attribute name for
   StringTemplate. The runtime accepts it as an alias of `GFM` in a format item, next to `MD`,
   `COMMONMARK`, `GITHUB_MARKDOWN`, `PLAIN` and `ASCII`. `EBCDIC` is an encoding, not a markup, and reStructuredText
   has no small renderer for the browser; both give plain text and one console warning.

6. Safety comes from Angular's sanitiser on `[innerHTML]`: it removes `<script>` and event
   handlers and makes a `javascript:` URL inert (`unsafe:javascript:`), measured in the spec.
   Rejected: `bypassSecurityTrustHtml`, which would let a text run code in its reader's browser.
   Rejected: DOMPurify as a second layer, one dependency more for what Angular already does.
   Angular keeps a `data:` URL, so OK-35 (overweging 7) adds a check on the scheme of a Markdown
   link or image, in a function of its own.

7. `marked` 15 is the renderer: it has no dependencies of its own, and 15 is the last series that
   runs on Node 18, the Node of the framework images (16 and later require Node 20). The pure pipe
   `markup` formats a text again only when its text or format changes.

8. The box is for reading: the compiler hands a box template no CRUD per item, so every text in
   it is read-only, and editing stays in a FORM. The route per concept knows the CRUD of its field
   and shows an editor when the field may be updated (OK-35).

9. `showLabels` is off by default. A MARKUP box usually holds one text, whose label the enclosing
   FORM or TABLE already shows; FORM's opposite default, `hideLabels`, would make the common case
   the one that needs an annotation.

Impact op de specificatie: none for the model. An interface that shows formatted text gains a
`BOX <MARKUP ...>` on the owner of the text, or the project adds a `Concept-<name>.html`. A format
per text needs a relation to a format concept.

Impact in productie: a project picks MARKUP up with the next framework release and a rebuild.
The frontend bundle grows by `marked`, a package without dependencies of its own. A text that was shown with its markup
characters is shown formatted only where the modeller asks for it; nothing changes elsewhere.

Technisch: `frontend/src/app/shared/atomic-components/atomic-markup/` (component, `markup.ts`
with its unit tests, `MarkupPipe`), `frontend/src/app/generated/.templates/Box-MARKUP.html`,
`marked` in `frontend/package.json`, documentation in
`docs/reference-material/built-in-box-templates.md`, regression in `test/projects/markup`.

---

**The format LATEX shows a LaTeX fragment with its mathematics, and leaves what it does not know readable**
OK-25 · geldig · 2026-10-01 · herkomst: interview met Stef over de Artefactenkaart (1 oktober 2026: "Voor LaTeX, doe de eerste route, zoals je aanbeveelt"), bouwt voort op OK-24

`app-atomic-markup` has a fifth format, `LATEX` (alias `TEX`), as a flag in `BOX <MARKUP LATEX>`
and as a value of the format item that `formatFrom` names. KaTeX renders the mathematics as
MathML. A converter in the framework formats headings, emphasis, quotes, lists and theorem-like
environments. An unknown command shows its argument, and an unknown macro in a formula shows as
text or as an operator name. The HTML of this format passes Angular's sanitiser, like that of
every other format; KaTeX builds the MathML afterwards, in the page.

Overwegingen:

1. The purpose is that a system which knows that a text is LaTeX shares that knowledge with the
   screen. The Artefactenkaart holds 28 claim texts in LaTeX with 516 formulas; shown as plain
   text they read as source code.

2. The format travels as data, through `formatFrom` (OK-24), so the knowledge "this is LaTeX"
   stays with the text. Rejected: converting LaTeX to Markdown in the importer of the project.
   The database then holds a converted text in place of the source, and the format is lost.

3. A text in a database is a fragment with the author's own macros. Measured on those 28 texts:
   `\lean` 64 times, `\mref` 40, `\claimquestion` 28, and `\why{...}` inside the calculational
   proofs. Rejected: latex.js (MIT), a LaTeX-to-HTML compiler. It stops at an unknown macro, and
   every claim has one.

4. KaTeX (MIT, active) does the mathematics, with MathML as output. The browser draws MathML
   itself, so the framework ships no KaTeX fonts or stylesheet. Rejected: KaTeX's HTML output,
   which needs both and whose inline styles the sanitiser removes.

5. An unknown macro in a formula would make KaTeX reject the whole formula. The converter
   defines such a macro on the spot: with an argument in braces as text, without one as an
   operator name. On the 28 texts all 516 formulas render; before this rule five did not.

6. Angular's sanitiser removes MathML from an HTML string. Rejected: marking the HTML of this
   format as trusted (`bypassSecurityTrustHtml`), which the first version did. Every escape in
   the converter would then be a security boundary, and the static analysis of the repository
   flags the bypass as a blocker. In the chosen design `renderLatex` gives HTML in which a
   formula is a `span` with its TeX source as text; that HTML is sanitised like any other. A
   directive then lets KaTeX build the MathML of each span as DOM nodes, with `trust: false`.
   No HTML string from the source passes the sanitiser by. Unit tests and the browser spec
   feed it a script tag and an event handler.

Impact op de specificatie: none for the model of a project that has no LaTeX. A project with
LaTeX texts fills its format relation with `LATEX` and shows the text in `BOX <MARKUP ...>`.

Impact in productie: the frontend bundle grows by `katex`. A text is formatted as LaTeX only
where its format says so; nothing changes elsewhere. A macro of a project shows its argument in
a `span` with the class `markup__cmd--<name>`, which the project may style in its own stylesheet.

Technisch: `latex.ts` with `latex.spec.ts`, `MarkupMathDirective`, `markup.ts`, the stylesheet of
`atomic-markup`, `Box-MARKUP.html`, `katex` in `frontend/package.json`, the documentation in
`docs/reference-material/built-in-box-templates.md`, and note `n7` in `test/projects/markup`.

---

**A person edits a Markdown text in its formatted form, and only the lines they edit change in the database**
OK-35 · geldig · 2026-11-20 · herkomst: AmpersandTarski/prototype#538, besluit Stef (11 November 2026: Markdown without formulas, BOX<MARKUP> for reading; 20 November 2026: "Ja, bouw #538 met de punten 1 tot en met 3. Zorg dat de securitymaatregelen gedocumenteerd zijn op de juiste plek."), bouwt voort op OK-24

Where a field of `app-atomic-markup` has update rights (its CRUD contains U) and holds one text in
`MARKDOWN` or `GFM`, the field is a WYSIWYG editor, Milkdown 7.23 (ProseMirror with remark), with
the preset commonmark and, for `GFM`, also gfm. It knows no formulas. The other formats, a field
with more texts, and every text in a `BOX<MARKUP>` keep what OK-24 gives them. A text is saved when
the focus leaves the editor and the person changed the document. The stored text is then the old
text in which the edited lines are replaced; where that merge would change what the text means, it
is the editor's Markdown. A Markdown link or image is drawn only with a URL without a scheme or
with `http`, `https`, `mailto` or `tel`, and never with a URL into the administration routes of
the framework, in the editor and in the reading mode alike.

Overwegingen:

1. The purpose is that a person writes a text in the form a reader sees, without the markup
   characters, in every Ampersand application whose interface allows an update. One project had
   built its own component for this, with the Markdown beside the formatted text.

2. A WYSIWYG editor reads Markdown into a document model and writes new Markdown from it, so it
   normalises what nobody typed. Measured on Milkdown 7.23 on 20 November 2026: `\.` and `\_` lose
   their backslash, `-` in a list becomes `*`, `---` under a table header becomes `-`, two spaces at
   the end of a line become a backslash, and a text gets a final line end. The texts of the
   Artefactenkaart hold regular expressions such as `-toets\.(py|sh)$`, where such a change alters
   the text, even though it renders the same.

3. The save therefore merges three texts: the stored text, the editor's Markdown of it before the
   person typed, and the editor's Markdown afterwards (`mergeEdit`, a three-way merge per line with
   node-diff3). A line the person did not touch keeps its stored spelling; an edited line takes the
   editor's. Where an edit and a normalisation touch neighbouring lines and the lines pair up one
   to one, only the edited line changes; where they do not pair up, as when the editor joins lines,
   that whole block takes the editor's spelling. The editor then parses the merged text and
   compares it with its own document; when they differ in meaning, it stores its own Markdown of
   the whole text (`textToStore`). A text opened and left without a change sends no request at all.
   Rejected: storing the editor's Markdown as it is, which changes every text on its first edit.
   Rejected: saving only when the person typed, without the merge, which still normalises the
   whole text on the first letter. Two mutations made the browser test fail: storing the editor's
   Markdown as it is ("the untouched paragraph keeps its backslash"), and saving without a change
   (43 PATCH requests for a visit without typing).

4. Formulas are off. With remark-math on, two dollar signs in one line make a formula, measured on
   `a\.py$ and b\.sh$`, which the editor then wrote back as `a.py\$ and b\\.sh\$`. With formulas
   off, the editor turns `\,` inside a `$$` block into `,`; the merge of overweging 3 keeps such a
   line as stored as long as nobody edits it. Rejected: `@milkdown/plugin-math`, which stopped at
   7.5.9 and is deprecated. Rejected: Milkdown Crepe, the only variant with formulas, which brings
   Vue and CodeMirror. A text with formulas in Markdown can get a format of its own when a
   project asks for it.

5. `BOX<MARKUP>` stays for reading (OK-24, overweging 8). Making it editable would turn existing
   boxes into editors wherever their interface allows an update. The Artefactenkaart edits its
   texts through a `Concept-<name>.html` and needs no editable box.

6. The editor builds its DOM itself, outside Angular's sanitiser. Its safety rests on three
   measures, decided by Stef on 20 November 2026.
   - A regression test in a real browser, Puppeteer with Chromium like the other browser specs in
     `test/projects` (the decision named Playwright). It opens 34 attack texts, after the XSS cheat
     sheets of OWASP and PortSwigger, in the reading mode and in the editing mode. Each attack sets
     `window.__xss` when it runs. The test also fails on an event handler, an element outside a
     fixed list of tags, a URL with a scheme that `safeUrl` does not allow, a URL into
     `api/v1/admin`, and any request of the page to that route. Three mutations made it fail: raw
     HTML drawn with `innerHTML` set the flag (`x24`), `safeUrl` returning every URL left
     `src="javascript:…"` and `data:` URLs on the page, and `safeUrl` without its checks on
     character references and administration routes let `data:` and `api/v1/admin` through.
   - A check of the code. ProseMirror creates the elements of a document from the schema with
     `document.createElement`, and raw HTML in a text is a node that shows its source as text.
     `check-editor-html.mjs` lists every place where HTML or code meets a string in the packages
     that the editor imports and in every package under them, 110 packages read from the lock
     file. Each of the eight places has been read and stands in the script with its reason; a new
     one fails the check. A security review of the diff on 20 November 2026 found no way to run
     script in either mode, and led to overweging 7 and issue #548.
   - Exact versions of the packages in `package.json` and the lock file, with `npm audit` and a
     security review in the merge-gate of a change to them (CLAUDE.md §2). On 20 November 2026
     `npm audit` gave the same 105 findings on the branch as on `main`, none in these packages.

7. The URL filter (`safeUrl`) sits in the drawing of the link and image nodes, so it covers a
   text that is loaded, typed or pasted, and the document keeps the URL as written. Current
   browsers run no script from the `src` of an image, but the filter makes that independent of the
   browser. Angular's sanitiser lets a `data:` URL through; the reading mode applies the same
   filter to every Markdown link and image through `walkTokens` of `marked`, so both modes allow
   the same schemes. `marked` leaves a character reference in a URL as written, so the filter
   decodes numeric references and refuses a `&` before the path, which catches `&#100;ata:` and
   `ms-msdt&colon;`. `tel:` is allowed: it runs no code, and contact links use it. A URL into
   `api/v1/admin` is refused, because several of those routes change the application on a GET,
   the installer among them; an image would call them for everyone who opens the text. The
   structural fix is POST for those routes (AmpersandTarski/prototype#548). Raw HTML in the
   reading mode keeps Angular's sanitiser as its only filter.

8. Milkdown loads with a dynamic import, in chunks of its own (about 490 kB, 135 kB over the
   network, measured in the production build on Node 18). An application without an editable
   Markdown text does not load it. The editor takes the separate packages, not `@milkdown/kit`,
   which depends on Vue.

9. A Content-Security-Policy for the whole framework would be a second wall behind the editor. It
   touches every application, and possibly templates with inline scripts, so it has an issue of
   its own, AmpersandTarski/prototype#547.

10. Two findings of the security review stay as they are. HTML pasted as a ProseMirror node for
    raw HTML is stored as raw HTML, while the same characters typed are stored escaped; the reading
    mode sanitises both. A save while the field has the focus overwrites a change that someone
    else stored in the meantime, as the text area does.

Impact op de specificatie: none. An interface that gives a Markdown text update rights through a
`Concept-<name>.html` with `format="MARKDOWN"` or `format="GFM"` gets the editor; a `BOX<MARKUP>`
stays for reading.

Impact in productie: a project gets the editor with the next framework release and a rebuild.
A stored text changes in the lines a person edits, and in a block around them where the editor
joined or split lines. From this release on, a Markdown link or image whose URL has another scheme
than `http`, `https`, `mailto` or `tel`, or leads into `api/v1/admin`, is drawn empty in every
interface, also in a `BOX<MARKUP>` that has no editor. The production build still succeeds on
Node 18; `nanoid` 6, under `@milkdown/utils`, asks for Node 22 or later in its `engines` and npm
warns about that. The initial bundle grows by about 11 kB, from 4.15 MB to 4.16 MB; its budget
warning of 4 MB was already exceeded on `main`.

Technisch: the code is in `markdown-editor.component.ts`, `markdown-merge.ts` and `safe-url.ts`
with their unit tests, in `markup.ts`, `atomic-markup.component.{ts,html,css}`, `shared.module.ts`
and `src/types/node-diff3.d.ts`. The packages `@milkdown/*` 7.23.0 and `node-diff3` 3.2.1 stand in
`frontend/package.json`. The documentation is in `docs/reference-material/built-in-box-templates.md`
(the sections "Editing Markdown" and "Safety of the editor") and `frontend-components.md`, and the
merge-gate in `CLAUDE.md` §2. The samples, templates, spec and `check-editor-html.mjs` are in
`test/projects/markup`.

---

**A table has a roomy and a dense stand; the modeler chooses where it starts, the user may switch**
OK-26 · geldig · 2026-10-01 · herkomst: interview met Stef over de Artefactenkaart (1 oktober 2026: "Is er een instelling om van de ruime opmaak naar de dichte opmaak te gaan? Want niet alles vraagt om een dichte opmaak. En wie stelt dat in? De gebruiker of de programmeur?"), AmpersandTarski/Ampersand#1166, besluit Stef, 22 oktober 2026

`BOX<TABLE compact>` and `BOX<FACETS compact>` start a table in the dense stand: every row is
one line, a long text ends in an ellipsis, and the table scrolls under its own header. Without
the annotation a table starts roomy, as before. A button at the right of the header row switches
between the two, and the browser remembers the choice per table until the tab closes. A click on
a dense row shows its full text.

Overwegingen:

1. The purpose is many rows on a screen where the data asks for it. Stef named this as what
   Excel gives him and a TABLE does not: "In Excel is het fijn dat ik veel data op m'n scherm
   krijg". On the Artefactenkaart a list of 181 requirements showed about twenty rows per screen.

2. Both the modeler and the user have a say, each with a different knowledge. The modeler knows
   whether a table is data or reading matter, so he sets the stand it starts in. The user knows
   what he is doing at this moment, so he may switch. Rejected: a setting of the user alone,
   which makes every table start roomy whatever its nature; and an annotation alone, which
   leaves a reader no way out of a dense table.

3. The choice of the user is kept per table, keyed on the interface and the box. One global
   switch would turn a reading list dense because a data list was. It lives in session storage
   and ends with the tab. Rejected: local storage, which keeps it across visits. The page on
   cookies and browser storage argues that a prototype needs no consent because what it stores
   in the browser disappears with the tab; a lasting preference would stretch that argument,
   and the stand a table starts in is already the modeler's to set.

4. The dense stand uses the table that is already there (`p-table` with its small size and its
   scrolling), so it adds no library. A spreadsheet library for selecting ranges and filling
   down is a separate question, in Ampersand#1166.

5. A row of one line hides the end of a long text. A click on the row shows it; a tooltip was
   rejected, because the cells hold components and a long text does not read in a tooltip.
   A dense row takes the keyboard focus, and Enter or Space does what the click does.

Impact op de specificatie: an interface gains `compact` where its table is data. Nothing changes
for an interface without it.

Impact in productie: every table header shows the density button. The stand of a user is stored
in the session storage of his browser under `tableDensity`, as one entry per table; it holds
names of interfaces and no data from the application, and the page on cookies and browser
storage lists it.

Technisch: `BoxTableComponent` (`compact`, `dense`, `toggleDense()`, `toggleRow()`), its template
and stylesheet, `Box-TABLE.html` and `Box-FACETS.html`, the interface `TicketsCompact` and eight
assertions in `test/projects/box-facets`.

**An application runs on a database, next to the databases of the contexts it reaches**
OK-27 · geldig · 2026-10-20 · herkomst: multi-context Ampersand, Ampersand #1509 and #1733

One Ampersand script can describe a system of several contexts. Every context lands on a
database, and each fact is stored once, in the database of the context that declares it.
A context has a database of its own, unless the statement `NAMED` puts several contexts on one
database; such a database has one application, that of the context which includes the others.
The compiler gives an application the tables of its own database, and a view for every table
in the database of another context. It does not know the name of that database on the server, so
it writes the placeholder `"{{db:<name>}}"`, in which `<name>` is the name of the database in the
model. The framework fills it in when it installs the database, from the setting
`mysql.contextDatabases` (`AMPERSAND_CONTEXT_DBNAMES`), a list of
`<name in the model>=<database name on the server>` separated by `;`.

A table of another context is a view in the database of the application, and every view that the
compiler generates is such a table. When the application deletes an atom, it leaves the rows of
those views alone.

A classification `CLASSIFY S ISA G` that relates concepts of two databases keeps a table for S and
a table for G. The application that states it stores every atom of S in the table of G as well:
when it adds the atom, and for atoms that another application added, at the start of every run
of the ExecEngine.

Overwegingen:

1. The name of a database is a fact of the deployment. It contains the name of the context and a
   version, and Ampersand makes no statement about version management. The framework already
   takes the name of its own database from the environment.
2. With a view, every query that the compiler generates keeps working unchanged, and reads or
   writes the one table in the database of its owner. No query is rewritten at run time.
3. A missing setting fails at installation, with a message that names the database.
4. The application that owns S does not know of a classification that another context states.
   So the stating application restores it, as it restores any rule that it enforces.
5. Whether a table belongs to another database follows from the database itself: the server
   lists the views in `information_schema.TABLES`. The name of a table says nothing about it,
   because contexts on one database keep their tables there as base tables, under names with the
   prefix of their context. A rule on the prefix of the name, as before compiler v5.12.0, deletes
   the rows of an atom in another database when the keys of the setting are database names.
6. Rejected: reading the views from `database.sql` at run time. That makes the text of a
   generated file a contract, and the database plug has the folder of the model only during
   installation.
7. Rejected: a mark per table in `concepts.json` that names its database. That is the structural
   form, but it needs a new release of the compiler, and the server already knows the answer.
8. Rejected: both the alias and the database name as keys in the setting. Every deployment would
   have to know that, and `ampersand deploy` writes the database names only.
9. Rejected: a second database connection per context. MariaDB evaluates a query over several
   databases on one server and commits a transaction over them atomically, so one connection
   does it. Databases on different servers are outside this choice.

Impact op de specificatie: none for a script with one context. The specification of systems of
contexts is `AmpersandData/FormalAmpersand/MultiContext.adl` in the Ampersand repository.

Impact in productie: the applications of a system share one database server, and the database
user reads and writes the databases of the contexts its application reaches. An application
without the setting behaves as before. A hand-written `AMPERSAND_CONTEXT_DBNAMES` uses the names
of the databases in the model as keys, from compiler v5.12.0 on.

Technisch: `MysqlDB::setContextDatabases`, `resolveContextDatabases`, `addAtom`, `deleteAtom`,
`isTableOfOtherContext`, `copyAtomsToGeneralization`; `Transaction::restoreClassifications`; the
scenarios `diamond`, `migration` and `shared-database` in `test/multi-context`.

---

**A front-end shows a link to an interface only when it has a route for that interface**
OK-37 · geldig · 2026-11-29 · herkomst: Ampersand v6.0.0 (the statement `FRONTEND`, DC-24 of Ampersand), the scenario `frontends` in `test/multi-context`

A menu item, a button in the section "New" and a link in the dropdown of an atom (`app-ifcs-dropdown`)
point to an interface that has a route in `INTERFACE_ROUTE_MAP`, the map of the interfaces that this
front-end contains. An interface that the back-end lists without such a route has no menu item, button
or link in this front-end. The search page already worked that way.

Overwegingen:

1. The purpose is that a front-end of a system shows only what it can open. Since Ampersand 6 a back-end
   can have several front-ends, and `ampersand proto --for-frontend <name>` generates the interfaces of
   one front-end: those for its roles and those without `FOR`. The back-end lists every interface of the
   roles that are active in the session, in the navbar and in `_ifcs_`.
2. Measured in the scenario `frontends`: the front-end Desk of the clerks contains `People` and
   `Staffroom`. With the role Manager active, the navbar that Desk passes on from Registry lists `Census`
   as well. The menu then had an item for `Census` whose link was `[undefined]`, and the dropdown of an
   atom led to `/`.
3. The route map is part of the generated front-end, so the decision needs no new information from the
   back-end, and a front-end with every interface of its back-end shows what it showed before.
4. Rejected: a back-end that knows its front-ends and filters the navbar per front-end. The back-end would
   need to know from which front-end a request comes, and two front-ends share its sessions.
5. Rejected: leaving the item in the menu with a message that this front-end does not offer it. A user of
   the desk has nothing to do with the interfaces of another front-end.

Impact op de specificatie: none. Which interfaces a front-end offers follows from the statement
`FRONTEND <name> ON <context> FOR <roles>`.

Impact in productie: a front-end that `ampersand deploy` generates for a `FRONTEND` statement shows only
the interfaces it contains. The application of a database, which contains every interface of its
back-end, shows what it showed before.

Technisch: `AppMenuComponent.menuItemsFrom` and `newSection`, `IfcsDropdownComponent.filteredIfcs`;
the test in `app.menu.component.spec.ts`.

---

**A search result offers the interfaces on the most specific concepts that can open it**
OK-40 · geldig · 2026-12-04 · herkomst: prototype#578, the owner of the Artefactenkaart (4 December 2026: "It seems enough to me to show only the most specific of the possible links.")

In the `_ifcs_` of a full-text search result, an interface is absent when another interface in the
same list is on a strict specialisation of its source concept. Interfaces on the same concept, and
interfaces on concepts that are not comparable, are all present. A result of a concept without an
interface of its own has the interfaces of its nearest generalisation. The authorisation of the
search and `AmpersandApp::getInterfacesToReadConcept` are the same as before.

Overwegingen:

1. The purpose is one button per way to open a result that shows something of its own. With
   `CLASSIFY B ISA A`, an interface on `A` and one on `B` open the same atom of `B`, and the one on `A`
   shows only the general part. In the Artefactenkaart every concept is a specialisation of one general
   concept with an interface, so almost every result had a second, generic button.
2. The filter lives in `SearchController`, because only the back-end knows the classification: the
   front-end receives an `id` and a `label` per interface.
3. The filter never empties a non-empty list, so the criterion "the session can open the concept in at
   least one interface", which decides whether a column is searched, has the same outcome as before.
4. Rejected: the filter in `getInterfacesToReadConcept`. `InterfaceExprObject`, `InterfaceExprObjectRef`
   and `UserLogger` use that function, and their lists of interfaces are outside the question of #578.
5. Rejected: the filter in the front-end, with the source concept and its generalisations per interface
   in the response. It covers the one case this choice leaves open: under OK-37 a front-end shows only
   interfaces it has a route for, so when the most specific interface belongs to another front-end and
   the generic one to this front-end, the result has no button there. That case needs a role that is
   active in a session of a front-end that does not contain that role's interfaces. It costs a change of
   the response, of the front-end and a browser test for a case nobody has reported.

Impact op de specificatie: none. Which interfaces a result offers follows from the `CLASSIFY` statements
and the interfaces of the model.

Impact in productie: a search result has fewer buttons in a model with classifications; a model without
`CLASSIFY` shows what it showed before. The regression project `search-most-specific` (`C ISA B ISA A`)
guards the three cases.

Technisch: `SearchController::interfacesToReadConcept` and `mostSpecific`.

---

**An application restores the classifications that a context on its own database states, and no others**
OK-38 · geldig · 2026-11-30 · herkomst: Ampersand#1776, the deployment of the scenario `shared-database` under the database users of Ampersand 6, Stef Joosten (30 November 2026: compiler first, then the framework release)

An application stores every atom of a concept in the table of a generalization that has a table of its own
only for the generalizations that `concepts.json` lists under `restoredGeneralizations`. The compiler lists
there the generalizations that a classification stated by a context on the database of this application
reaches; in a script of one context these are all generalizations. The list governs the restoration before
the rules are evaluated, the addition of an atom and its deletion. Without the list, from a compiler before
6.1.1, the application takes every generalization, as before.

Overwegingen:

1. The purpose is that an application writes the database of another context only where the semantics
   allows it: where a context on its own database states a classification whose generic concept belongs to
   that context (OK-27, and `memorybank/multi-context/database-rights.md` in the Ampersand repository).
2. Measured in the scenario `shared-database`: School, on the database Campus, states
   `CLASSIFY Library.Member ISA Person`, and Town reads Campus. Town restored the classification as well, and
   under the database user that `ampersand deploy` gives Town, with `SELECT` on Campus only, its installation
   answered 500 (error 1356). The application of Campus restores it already.
3. The generated files of Town were identical whether Town or School stated the classification, so the fact
   has to come from the compiler, which knows from which context every statement comes.
4. Rejected: deciding from the location of the tables, for instance skipping a classification whose two
   concepts belong to one other database. A context may state such a classification, as the migration context
   does for the two versions of Kurk, and then it has to restore it.
5. Rejected: skipping a classification when the database refuses the write. That turns a missing right into
   silence: the migration would copy nothing and report success.
6. Rejected: reading the rights of the database user from the server. The behaviour would then depend on the
   deployment instead of the script, and a deployment with too few rights would fail without a message.

Impact op de specificatie: none. Which classifications a context states follows from its `CLASSIFY` statements.

Impact in productie: an application that reads a database of other contexts installs under the rights that
`ampersand deploy` generates. In a script of one context nothing changes.

Technisch: `Concept::getRestoredGeneralizations`, `Transaction::restoreClassifications`, `MysqlDB::addAtom`
and `deleteFromSpecializationTables`; in Ampersand the metadata `multicontext.classify` (`flattenSystem`),
the field `restoredGeneralizations` in `concepts.json` and `writtenDatabases` of `ampersand deploy`.

---

**The restoration of a classification reads without locks and writes only the atoms that are missing**
OK-44 · geldig · 2026-12-28 · herkomst: prototype#621, the design ledger of LightBrain (Werkplaats#382), Stef Joosten (28 December 2026: "pak #621 op tot en met de release")

Before the rules are evaluated, the application reads with a plain `SELECT` which atoms of a specific concept
the table of a restored generalization lacks, and inserts those atoms by value. When no atom is missing, it
writes nothing.

Overwegingen:

1. The purpose is that a request that changes nothing answers without waiting for the transaction of another
   request. Every request restores the classifications when it sets up its session, also a GET, because
   `AmpersandApp::setSession` runs the ExecEngine and that run begins with the restoration.
2. The restoration was one `INSERT … SELECT` per classification. Under REPEATABLE READ, the isolation level
   of MariaDB that the framework leaves as it is, such a statement puts a shared lock on every row it reads. A transaction
   that had added an atom of the specific concept held that row until it ended, so every other request waited
   for it, and got error 1205 after the lock wait timeout of 50 s.
3. Measured on the ledger of LightBrain (framework v3.3.6): during a PATCH that made one new atom and took
   94 s, a GET in an existing session and a GET without a cookie both answered HTTP 500 after 50.4 s. In the
   regression project `reader-during-write` a reader in an existing session and one in a new session each
   waited 39.8 s for a transaction held open for 40 s, on this statement, and answer in 0.1 s with this choice.
   The writer of that project is a database connection that adds an atom as `addAtom` does; whether a request
   of a model with rules waits on another statement of a real transaction is measured on that model.
4. A plain `SELECT` is answered from the snapshot of the transaction, without locks, as in `materializePairs`
   (prototype#600). In that snapshot the atom of an open transaction does not exist. The request that adds
   it stores it in the table of the generalization itself (`MysqlDB::addAtom`), so nothing is lost.
5. Two requests can find the same missing atom. The insert sets the concept columns of a row that exists
   already to the same atom, as the insert of a single atom does, so the second request changes nothing.
   It does wait for the first if that one is still open: measured, a reader waited 19.8 s for a transaction
   that had inserted the same atom in the table of the generalization and stayed open for 20 s. That happens
   only for an atom that another application committed, so in a system of contexts, and it happened with
   the `INSERT … SELECT` as well.
6. Which classifications an application restores stays as OK-38 states it.
7. Rejected: leaving the restoration out for a classification within one application, where `addAtom` keeps
   it already. An application of another context may write a table in the database of this application
   without knowing the classification, as the migration context does (OK-27), and the generated files do not
   say whether one does. The gain would be small: on the ledger of the Werkplaats, with 48 pairs of tables
   and 4,606 artefacts, the reads of one restoration take 9 to 10 ms together, measured in the database. A
   reader in a system of contexts would still wait.
8. Rejected: READ COMMITTED for the restoring statement or for the connection. The isolation level holds for
   a whole transaction, and under READ COMMITTED every rule query of a transaction reads another state of the
   database.
9. Rejected: no ExecEngine run while a session is set up. A new session adds an atom of SESSION, and the
   rules over it, such as the allowed roles, are maintained by that run.

Impact op de specificatie: none.

Impact in productie: the restoration of classifications in a request no longer waits for a running transaction
that adds an atom of a specialisation with a table of its own (`REPRESENT … TYPE MULTITABLE`, or a concept of
another context). A transaction that makes atoms takes as long as before; prototype#622 is about that time.

Technisch: `MysqlDB::copyAtomsToGeneralization` and `insertAtomsInTable`; the regression project
`reader-during-write`.

**The meta population is the part of the initial population in the namespace of the meta model**
OK-45 · geldig · 2026-12-28 · herkomst: prototype#625, measured on a trial of the Artefactenkaart of the Werkplaats on framework v3.3.9

A concept or a relation belongs to the meta model when its name begins with `PrototypeContext.`. The meta
population of a model consists of the atoms of those concepts and the pairs of those relations in
`populations.json`.

Overwegingen:

1. The purpose is that an application that follows a new model without a full reinstall has, after
   `metapopulation/cleanup` and `metapopulation/install`, the roles, the interfaces and the access of that
   model. The cleanup compares the access pairs in the database with the meta population (prototype#599), and
   the install imports the meta population.
2. The meta model was named by two lists in `ProtoContext`, of six concepts and thirteen relations, and a
   concept was compared with them by its label, a relation by a signature built from labels. The lists hold
   names. The compiler gives `PrototypeContext.Role` the label `Role`, so nothing matched and the meta
   population was empty.
3. Before v3.3.8 an empty meta population meant that `metapopulation/install` imported nothing. In v3.3.8,
   v3.3.9 and v3.4.0 the cleanup removes every access pair that the meta population lacks, so it removed them
   all. Measured on the Artefactenkaart, a model with 180 interfaces: `ifcRoles`, `isPublic` and `isAPI` went
   from 188, 168 and 87 pairs to 0, and every interface answered 403 until an import. Measured on the
   regression project `stale-interface-access` at v3.4.0: after the cleanup `ifcRoles` held none of the 8
   pairs of the model.
4. A name identifies a concept or a relation; a label is what a reader sees. So the name decides, and
   `Relation::getSignature()` returns the signature of the compiler, which has the names of the concepts.
5. The namespace decides, because the compiler decides what the meta model contains, and it grows. The lists
   lacked `ifcConcept`, which a later compiler added with the rule that every interface has a concept.
   Measured with the lists compared by name: an install with `defaultPop=false` answered 500 on that rule,
   for all 8 interfaces of the regression project.
6. A relation that a script declares on a concept of the meta model, such as
   `Kernkaart.artefactBegrip[Kernkaart.Artefact*PrototypeContext.ConceptName]`, has a name in the namespace
   of the script. Its pairs are population of the application.
7. `populations.json` has no pairs of the relations of the navigation menu or of a session: 0 pairs in each
   of them, in the regression project and in the Artefactenkaart. So an install of the meta population leaves
   a menu that a user edited as it is.
8. Rejected: adding the missing relations to the lists. They would be complete until the next addition of
   the compiler, and what is missing shows only in an install without the initial population.
9. Rejected: comparing in the cleanup with the pairs of the three access relations in `populations.json`,
   and leaving the install as it was. An application that calls the cleanup and the install would then lack
   the access of an interface that the new model adds or narrows, until it also imports `populations.json`.

Impact op de specificatie: none.

Impact in productie: `metapopulation/cleanup` keeps the access pairs that the model defines.
`metapopulation/install` imports the roles, the interfaces, their labels and their access, and its
transaction satisfies the invariants; it imported nothing. `admin/installer?defaultPop=false` installs an
application with its roles and access and without the population of the script; on the regression project
at v3.4.0 it answered 500. `admin/utils/regenerate-all-atom-ids` skips the roles and the interfaces, as its
code intends; it renamed them. An application that calls the cleanup, the install and an import of
`populations.json` ends in the same state as before v3.3.8, and its interfaces stay open between the steps.

Technisch: `ProtoContext::containsConcept` and `containsRelation`, `Model::getMetaPopulation`,
`Relation::getSignature`; the regression project `stale-interface-access`.

**The Dockerfile pins the PHP patch release, so that every release of the framework states which PHP it carries**
OK-28 · geldig · 2026-10-21 · herkomst: Stef, 21 October 2026 (the PHP leak CVE-2026-109618 and CVE-2026-109619; "bouw met tag php-8.3.36"), v2.18.1

The framework image builds `FROM php:8.3.36-apache-bookworm`. A new PHP patch release reaches the
framework through a change of that line and a new release of the framework.

Overwegingen:

1. The purpose is that a release of the framework carries a known PHP. On 21 October 2026 the
   framework built on the floating tag `php:8.3-apache-bookworm`; that tag still carried PHP 8.3.35
   hours after php.net released 8.3.36, so a release that day would have shipped the vulnerable PHP
   under a new version number without anyone noticing.
2. With the pin, a release whose base image does not exist yet fails to build, which is visible,
   instead of building on an older PHP, which is not.
3. A project learns the PHP of its framework version from the Dockerfile and the changelog, without
   running the image.
4. Rejected: keep the floating tag and check the PHP version after the build. That check depends on
   someone looking, and a release is published by the same run that builds it.

Impact op de specificatie: none.

Impact in productie: every PHP patch release asks for a commit to the Dockerfile and a release of
the framework; Renovate or Dependabot can propose that commit. Projects that pin the framework
version, such as the Moestuin-app and the Artefactenkaart, get the new PHP when they raise that pin.

**A relation that the compiler stores as a view is read like a table and never written; the cascades of deleting and merging an atom pass it by, and a direct write is refused with a message**
OK-30 · geldig · 2026-10-27 · herkomst: AmpersandTarski/Ampersand#1744 (compiler option `--derived-views`, field `storage` in relations.json), the answers of the researcher of that issue (27 October 2026)

The compiler can generate a derived relation, `ENFORCE r := term`, as a database view on the SQL
of its term, and marks it with `"storage": "view"` in `relations.json`. The framework reads the
field in `Relation::__construct`; a file without it, from an earlier compiler, means `"table"`.
A view relation answers every read as a table does. `Relation::deleteAllLinks`, which
`Concept::deleteAtom` calls for every relation of the atom's concept, does nothing on a view;
`Concept::mergeAtoms` skips a view; `Relation::addLink`, `deleteLink` and `empty` on a view throw a
`BadRequestException` that names the relation and says how to change it.

Overwegingen:

1. The purpose is that a prototype with views behaves as a prototype with tables for everything
   that reads, and tells the user what cannot be done instead of failing in the database. Without
   this choice, deleting any atom that occurs in a derived relation, every `SESSION` atom among
   them, ended in a MariaDB error on the `DELETE` or `UPDATE` of the view.
2. The pairs of a view follow the relations its definition reads. Deleting an atom removes its
   pairs from those relations, so the view loses them without a write; the cascade has nothing to
   do and is not an error. A merge moves the pairs of the base relations; the view follows.
3. A direct write is an error of the model or of the caller: a field on a view that an interface
   lets a user edit (the compiler makes such a field read-only and warns), an ExecEngine rule that
   inserts into it, an import that carries pairs for it. The message names the relation and the
   two ways out: change the base relations, or compile the relation as a stored table
   (`--materialize`, or without `--derived-views`).
4. Rejected: letting the database refuse the write. Its message names a view and a column, and
   the user of a prototype cannot act on it.
5. Rejected: a silent no-op on a direct write. The caller would believe the pair was written.

Impact op de specificatie: none.

Impact in productie: none until a compiler emits the field; with such a compiler and
`--derived-views`, deleting and merging atoms work in a prototype with views, and a write to a view
answers 400 with the message above. The delta route records no pair for a view, because the compiler
emits no delta table for it.

**Deleting an atom removes its links before the atom itself, and the framework reports a refusal by a foreign key as a fault of the application, which the user cannot cause**
OK-31 · geldig · 2026-10-29 · herkomst: AmpersandTarski/Ampersand#1744 (compiler option `--foreign-keys`), the two considerations of Stef Joosten (29 October 2026), test H6 of the falsification experiment of that issue

`Concept::deleteAtom` removes every link of the atom (`deleteAllLinksWithAtom`) before it deletes
the atom from the plugs. `MysqlDB::doQuery` turns MariaDB errors 1451 and 1452, a refused
reference, into a `DatabaseGuardException`, a `FatalException`. The `ExceptionHandler` answers
it with status 500 and a fixed message that tells the user the fault is in the application, not
in what the user did, and that the supplier should hear of it with the time of the message; in
debug mode the database error follows.

Overwegingen:

1. The compiler option `--foreign-keys` puts a `FOREIGN KEY` on every column that holds an atom.
   Code that goes into production follows the generally accepted principles of good SQL, and a
   reference is a foreign key there (Stef Joosten).
2. The constraints are a second line of defence, as the fatals in the Haskell code of Ampersand
   are: they guard the tables also against code that writes them directly, and they are not
   meant to fire for a user. When one fires anyway, the user should see that this is a deep
   fault and call the supplier (Stef Joosten). The framework guarantees the references of its
   own writes, so a refusal through the framework is a defect of the framework or of the
   generated code; `FatalException` already means "SHOULD not occur".
3. MariaDB checks a foreign key at every statement; it has no deferred constraints. Test H6
   drove a prototype with `--foreign-keys` through its REST API: creating atoms, adding and
   removing links and reinstalling passed, and every deletion of an atom was refused with error
   1451, because `deleteAtom` deleted the row of the atom first and its links after. The end
   state of the transaction was correct; the state in between was not. With the links removed
   first, the same fifteen requests pass, also with `--derived-views`. The event
   `AtomEvent::DELETED` now fires after the links are gone; the framework has no listener
   on it, so only an extension of a project that reads the links of the deleted atom in
   such a listener notices the change. H6 did not merge atoms; `mergeAtoms` moves the
   links and then deletes the atom, which removes any remaining link first.
4. Rejected: `ON DELETE CASCADE` in the generated foreign keys. The database would remove pairs
   that the framework does not see, so the delta tables and the affected conjuncts would miss
   them.
5. Rejected: `SET FOREIGN_KEY_CHECKS=0` around the deletion. It switches the guard off at the
   moment it is meant for.
6. Rejected: the general message of a `FatalException` ("A fatal error occured. For more
   information see server log files"). It does not tell the user that the fault is not theirs,
   nor whom to call.

Impact op de specificatie: none.

Impact in productie: none without `--foreign-keys`, apart from the order in which a deletion
writes; the result of a deletion is the same. With the option, deleting an atom works, and a
write that breaks a reference answers 500 with the message of overweging 2 instead of a general
error.

**With the door on, a session holds exactly the roles that the request presents: from the groups header of a trusted proxy, or from a bearer token that the framework checks itself**
OK-32 · geldig · 2026-11-03 · herkomst: Werkplaats#132 (the artefact map of LightBrain on a server, behind a password per person), Stef Joosten (3 November 2026: "Een passkey voor mensen en een token voor machines", roles linked to persons in the identity service, "applicaties die niet weten wie hun gebruiker is maar alleen hun rol kennen")

The setting `session.door` is `null` by default, and then nothing changes. With `session.door: proxy`, every
request gives the session the roles it presents. A request with `Authorization: Bearer <token>` presents the
roles in the claim `scp` (or the space-separated `scope`) of that token, after the framework has checked its
signature against the key set of `session.door.tokenIssuer`, its algorithm (asymmetric only), its issuer, its
audience (`session.door.tokenAudience`) and its expiry; a token that fails a check ends the request with 401. A
request without a token presents the names in the header `session.door.groupsHeader` (default
`X-Auth-Request-Groups`), comma-separated, provided the request comes from an address in
`session.door.trustedProxies` when that setting is given. A request that presents neither gets the role
Anonymous. Of the presented names, only roles that the script declares count, and never ExecEngine, SYSTEM, Any
or Anonymous. The allowed roles of the session become exactly the presented roles, plus Anonymous; one of them
is active, an active role stays active as long as it is allowed, and otherwise the first presented role becomes
active.

Overwegingen:

1. The purpose is that a prototype can run on the internet behind an identity service, with a passkey for every
   person and a token for every machine, while the roles in the script decide what each visitor may do. Until
   now the framework knew two states: login off, where every session gets every role, and login on, where SIAM
   or a login route in the model sets `sessionAccount` and the roles follow from the account. The artefact map
   of LightBrain therefore ran with login off behind a password per person in Caddy, and every person and every
   machine could read and write everything.
2. Authentication stays outside the framework. A passkey is a cryptographic challenge and response that no rule
   in a model can verify, and an identity service such as Pocket ID does it for every application at once. The
   framework already separated the two: `AmpersandApp::login()` takes an account that is already authenticated.
   The door goes one step further and takes roles instead of an account, because Stef wants applications that
   know only the role of their visitor. A session with roles needs no `Account`, no `sessionAccount` and no
   SIAM, so `session.loginEnabled` stays false: with that setting on and no SIAM, `SessionController` throws
   on every navigation request (`Session::getSessionAccount`).
3. The roles are set on every request, not only when the session starts. A group that the administrator takes
   away in the identity service must close the door at the next request, and the PHP session cookie outlives
   the groups of the moment. Measured in `test/projects/door`: a session that presented Editor and Reader and
   then only Reader, loses Editor at once.
4. `sessionActiveRoles` is UNI in the PrototypeContext of the compiler, and its ENFORCE allows Anonymous to every
   session. The door respects both: it leaves Anonymous allowed, makes one presented role active, and keeps the
   role that the visitor chose in the role menu as long as it is allowed. Activating all presented roles, as the
   framework does with login off, leaves only the last one active; the first run of `test/projects/door`
   showed that.
5. The framework believes the groups header because the proxy is the only way in, which is a condition of the
   deployment. Apache drops a header spelled with underscores (measured on 3 November 2026 with
   php:8.3.36-apache-bookworm: `X_Auth_Request_Groups` did not reach `$_SERVER`), so the spoofing of
   CVE-2026-52845, which needs `php_fastcgi` in Caddy, does not reach a prototype behind `reverse_proxy`.
   `session.door.trustedProxies` narrows the trust to the addresses of the proxy, for a deployment where the
   network cannot guarantee it. Two lines of the same header arrive as one, joined with ", ".
6. A machine sends a bearer token that the framework checks itself, because the token comes straight from the
   identity service and a proxy would only pass it on. Only asymmetric algorithms are accepted, so that neither
   `none` nor HS256 with the public key as secret can forge a token. The keys come from the OpenID
   configuration of the issuer and are cached for ten minutes; an unknown key id fetches them again, at most
   once a minute, so that forged key ids cannot make the application a load on the identity service. Pocket ID
   v2.19.2 puts the permissions of a machine in both `scp` and `scope`
   (`backend/internal/oidc/provider.go`, `JWTScopeClaimKey: jwt.JWTScopeFieldBoth`). `firebase/php-jwt` v7.2
   does the cryptography.
7. Apache passes the `Authorization` header to PHP only with `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1`
   (measured: without it `$_SERVER` has no `HTTP_AUTHORIZATION`). The production image gets that line from
   `apache-conf/.htaccess`, the dev image from `docker/apache/000-default.conf`.
8. Rejected: an OIDC client in the framework that sends the browser to the identity service itself. It would
   put sessions, redirects and token refresh in PHP, where oauth2-proxy already does them, and the 2021 OAuth
   module was removed from the framework for that reason (commit `953dd140`).
9. Rejected: a `login()` with an account per visitor that the door creates. It would write a person into the
   population of an application that only wants to know roles, and it would need SIAM or an equivalent in
   every script.
10. A role that the script declares only with `ROLE X MAINTAINS ...` has no atom in `PrototypeContext.Role`:
    compiler v5.15.0 populates that concept with the roles of FOR-clauses and its own roles, while
    `roles.json` lists every role. Measured on the kern of the Artefactenkaart: `Registerwachter` and
    `Wachter` were in `roles.json` and not in the population, and a person with such a group got no role.
    The door therefore adds the atom of a declared role that lacks one; the names it handles are declared
    roles already, so it adds nothing a script does not name.

Impact op de specificatie: none. A script declares its roles and uses `FOR` as before; the names of the roles
are the names of the groups and permissions in the identity service, so a role name holds no comma, and a role
for machines is an OAuth scope token (OK-33).

Impact in productie: none while `session.door` is null. A deployment that switches it on puts an identity service
and a proxy in front of the prototype, publishes no port of the prototype itself, and configures the issuer and
the audience for machines. A machine request without a cookie starts a new session atom, which the existing
garbage collection removes after `session.expirationTime`.

**The identity service knows every role of the script, as a group for people and as a permission for machines, because a program in the image adds what is missing after every deployment**
OK-33 · geldig · 2026-11-03 · herkomst: Stef Joosten (3 November 2026: "Ik wil ook dat Caddy tenminste alle rollen kent die het Ampersand script noemt"), OK-32, Werkplaats#132

`backend/bin/door-sync-roles.php` reads `backend/generics/roles.json` and sees to it that Pocket ID has a group
for every role, an API with `session.door.tokenAudience` as its resource, and a permission for every role on that
API. It adds and never removes. ExecEngine, SYSTEM, Any and Anonymous get neither. A role whose name has a comma
or fewer than two characters is an error, and the program exits 1. A role whose name is not an OAuth scope token,
or one that Pocket ID reserves, gets a group and no permission, and the report names it.

Overwegingen:

1. The purpose is that an administrator can give every role of the script to a person or a machine without
   typing its name, and that no role exists in the script that the identity service cannot give. Stef asked
   that the door knows at least all roles of the script; more is allowed, because Pocket ID may serve other
   applications.
2. The compiler already writes the roles of the script in `roles.json`, so the program reads the script's own
   list and needs no change of the compiler.
3. It removes nothing. A group that the script no longer names may still belong to another application, and
   removing a permission takes its grants away from machines. `PUT /api/apis/{id}/permissions` of Pocket ID
   replaces the full set, so the program sends the existing permissions along; Pocket ID keeps a permission
   whose key stays, with its id and grants (`UpdatePermissions` in `backend/internal/api/service.go` of
   Pocket ID v2.19.2).
4. Pocket ID accepts a group name of 2 to 255 characters and a permission key that is an OAuth scope token
   (RFC 6749: printable ASCII without space, double quote or backslash) other than six names it reserves for its
   own scopes. In the scripts of the Werkplaats, VoedselVeurElkaar, LightBrain and FC5 no role has a space or a
   comma, and one role is named `Coördinator`. Refusing such a role would stop the deployment of a working
   application for a capability it may not need, so it gets its group and a note.
5. A comma in a role name is an error, because oauth2-proxy passes the groups comma-separated and the door could
   not tell the role from two others.
6. Rejected: the synchroniser inside the framework at every request or at installation. It would put the API key
   that can change every group in the environment of every PHP process, and make a request wait on Pocket ID.
   A separate program that a deployment runs once keeps the key in one place.
7. Rejected: a synchroniser in each project's deployment scripts. The rule "group name = role name = permission
   key" belongs to the door, and a copy per project would drift.

Impact op de specificatie: none.

Impact in productie: a deployment with the door runs the program after the prototype has started, with an API key
of Pocket ID in the `.env` of the server. That key can change every group and permission, and deserves the care
of a master key.

**Under the door, access follows every allowed role through an interface of the script that `rbac.accessibleInterfacesIfcId` names, and the environment variable `AMPERSAND_ACCESSIBLE_INTERFACES_IFC` sets that setting**
OK-34 · geldig · 2026-11-03 · herkomst: Werkplaats#132 (the machine account `werkplaats` that may reach one interface of the artefact map, decided by Stef Joosten on 3 November 2026), OK-32, the measurement of the active role on the artefact map of the Werkplaats (3 November 2026)

The framework keeps deciding access as it did: from the interface that `rbac.accessibleInterfacesIfcId` names, or
otherwise from the one active role. A script that wants access from every allowed role declares an interface such as

```
INTERFACE Access FOR ExecEngine : PrototypeContext.sessionAllowedRoles;PrototypeContext.ifcRoles~
   \/ PrototypeContext.sessionAllowedRoles;(I[PrototypeContext.Role] - ("Anonymous"[PrototypeContext.Role] \/ "Stampreporter"[PrototypeContext.Role]));V[PrototypeContext.Role*PrototypeContext.Role];"Any"[PrototypeContext.Role];PrototypeContext.ifcRoles~
   cRud BOX<TABLE> [ "interface" : I[PrototypeContext.Interface] cRud ]
```

and names it in that setting. The environment variable `AMPERSAND_ACCESSIBLE_INTERFACES_IFC` sets the setting as well.

Overwegingen:

1. The purpose is that a machine role reaches only the interfaces that name it, while a person with more roles
   reaches all their interfaces and every prototype with the door off stays open as before. With the door,
   `sessionActiveRoles` is UNI in the PrototypeContext of the compiler, so access from the active role makes a
   person with two groups switch roles, and a role-less interface opens for every authenticated role, a machine
   role included.
2. Putting `FOR` a person's role on every interface does not work with the door off. Such a prototype allows every
   role and keeps one active, the last one: on the artefact map of the Werkplaats that was SYSTEM (measured on
   3 November 2026), so every interface `FOR` another role would close there.
3. The setting already existed and needed no change of the framework. `test/projects/door-access` (door on) and
   `test/projects/door-access-off` (door off, active role Stampreporter) measure the interface above: two roles
   open both without switching, a token with only Stampreporter opens its own interface and nothing role-less,
   and with the door off every interface opens. The path was not guarded by any project before.
4. The rules that a session maintains still follow the active role (`AmpersandApp::setRulesToMaintain`); a person
   sees the signals of one role at a time and switches in the role menu.
5. Rejected for now: access from the allowed roles as the default of the framework. It changes the contract of
   `test/projects/any-role`, where an interface `FOR` a role opens only while that role is active, for every
   prototype; the setting lets a script choose it.
6. Rejected: excluding service roles (`SERVICE X MAINTAINS`, `isService` in `roles.json`) from the wildcard in the
   framework. It asks every machine role for a rule to maintain, and how the compiler unites `FOR X` with
   `SERVICE X` was not measured.

Impact op de specificatie: a script that uses the door with machine roles declares the interface above, with its
own machine roles in place of Stampreporter, and names it in `rbac.accessibleInterfacesIfcId`.

Impact in productie: none for a prototype that does not set the setting.

---

**With the door on, a session of a visitor who presents a role of the script has the actor of that visitor: an atom of `Actor` that follows from the subject, the same at every visit**
OK-41 · geldig · 2026-12-10 · herkomst: prototype#590, Ampersand#1802, Stef Joosten (the decisions about `ACTOR` and work baskets of December 2026), OK-32, prototype#632 (Ampersand 7.0.0)

In a script with the concept `Actor`, and with the door on, every request relates its session through
`sessionActor` to one atom of `Actor`. That atom is the first 32 hexadecimal characters of the SHA-256 of
the subject of the visitor. The subject is the claim `sub` of a bearer token that passed the checks of
OK-32, and without a token the header `session.door.userHeader` of a trusted proxy. A visitor without a
subject, or without a role that the script declares, has no actor, and the session is anonymous. The
actor is in `isUser`, and `actorRoles` holds exactly the roles of the request. The claims of the visitor
are in the relations that the API `ActorClaims` of the script names, from the moment the session gets its
actor.

Overwegingen:

1. The purpose is that a violation of a process rule can lie with a user (Ampersand#1802): with an actor
   that the term after `TO` of a statement `SIGNAL` gives, or with the user who takes it. The compiler
   states that in rules over `sessionActor`, so the framework says who the session is, and the same person
   in two browsers is one actor.
2. The atom follows from the subject and is not the subject. An atom appears in addresses and in the log,
   and a subject can be an e-mail address. A hash needs no table that maps subjects to atoms, and 128 bits
   keep two subjects apart.
3. A token wins over the headers of a proxy, in the subject and in every claim. The token is the word of
   the identity service that the framework checks itself; a header next to it is the word of whoever sent
   the request. `test/unit/DoorTest.php` and the spec of `test/projects/actors` guard this.
4. A visitor without a role of the script has no actor. Such a visitor can open nothing but what
   Anonymous may open, and `Actor` would otherwise hold everyone who ever passed the identity service.
5. `actorRoles` follows the request, on every request, because a rule of the compiler takes the work of
   a user who lost a role away from that user, so that it lies with the roles of its rule again. The application learns of a role that the
   administrator took away at the next request of that user; until then the work lies with that user.
6. The claims reach the script through an API of the script, `ActorClaims`, with `I[Actor]` as its term
   and the name of a claim as the label of a field. The script thereby chooses which personal data it
   keeps, and in which relation. A field of a claim that the visitor does not present is empty. The
   framework writes these fields itself, whatever their CRUD says, because no role of a user writes them.
7. The claims are read when the session gets its actor and not at every request, which saves a
   comparison per field per request. A name that changes in the identity service arrives with the next
   session.
8. Every check of a token is done each time the claims are asked, twice per request. An answer that the
   framework kept for the second question outlived the key set and the settings it was checked with:
   `test/unit/DoorTest.php` accepted a token with an unknown key through it.
9. Rejected: relations for name and e-mail address that the compiler adds to every script with `Actor`.
   Every such script would keep personal data, also one that needs only to tell users apart.
10. Rejected: an actor from a login module of the framework. The application would know accounts again,
    which OK-32 placed outside it.
11. With the door off no session has an actor. A violation then has no causer and lies with the roles that
    maintain its rule, which every session in such a role sees: the behaviour of a script without actors.

Impact op de specificatie: none in the framework. A script that wants the name or another claim of its
users declares `API ActorClaims ON <context> : I[Actor] BOX [ "<claim>" : <relation> ]`.

Impact in productie: two settings, `session.door.userHeader` (default `X-Auth-Request-User`) and
`session.door.claimHeaders` (default the e-mail address and the user name as oauth2-proxy passes them),
with the environment variables `AMPERSAND_DOOR_USER_HEADER` and `AMPERSAND_DOOR_CLAIM_HEADERS`. The proxy
passes the subject in the user header; the header counts under the same trust as the groups header.
`Actor` holds one atom per visitor who ever presented a role. A script without `Actor`, and a prototype
with the door off, behave as before.

Technisch: `Door::visitorFromRequest` and `Door::actorId` give the visitor and the atom. `Session::holdActor`
maintains `sessionActor`, `isUser` and `actorRoles`, and `Session::importClaims` writes the claims with
`InterfaceExprObject::replaceBySystem`. `ProtoContext` names the relations that the compiler adds.

---

**The violations of a conjunct whose query names the session are evaluated for the session that asks, and stay outside the cache that all sessions share**
OK-42 · geldig · 2026-12-10 · herkomst: prototype#590, Ampersand#1802, OK-41, prototype#632 (Ampersand 7.0.0)

A conjunct whose query contains `_SESSION` is evaluated every time its violations are read, and its
violations are not in the conjunct cache. Every other conjunct is cached as before.

Overwegingen:

1. The purpose is that the signal of a violation reaches only the sessions that may see it: those of an
   actor it lies with, of an actor that draws from such an actor, and of a role it lies with. The compiler
   states that in the rule itself, as a term over `"_SESSION";sessionActor`, so the violations of such a
   rule differ per session.
2. The cache keeps the violations of a conjunct under the name of the conjunct, for all sessions. With
   `Conjunct::dependsOnSession` answering false, five checks of the spec of `test/projects/actors` failed
   with the rules of Ampersand 6.7:
   a colleague sees the work that lies with someone else.
3. The cost is a query per such conjunct per read of `app/notifications`. In `test/projects/actors`, with
   four process rules and about ten requests, that read takes 20 ms with and without this choice (median
   of 40 reads). The cost grows with the population of the rule, where a cached conjunct costs a lookup:
   with 4,005 open violations the read takes 70 ms, against 24 ms for the same script without actors
   (`memorybank/actors-transaction-time/results.md`). These figures are of the rules of Ampersand 6.7; the rules of
   7.0.0 are not measured yet (point 6 of prototype#632).
4. A script that already had a rule over `"_SESSION"` gets the violations of the session that asks,
   where it used to get those of the session that filled the cache.
5. Rejected: a cache per session. Every transaction that touches the rule would empty the entry of every
   session, and under the door a machine starts a session per request.
6. Rejected: selecting the signals of a session in PHP, by actor. The framework would then know the
   meaning of `liesWith` and `draws`, which belongs to the script that the compiler generates.

Impact op de specificatie: none.

Impact in productie: a prototype without a rule over `"_SESSION"` behaves as before. One with actors
evaluates the signal rules of the session at every read of the notifications.

Technisch: `Conjunct::dependsOnSession`, read in `Conjunct::getViolations`, `Conjunct::evaluate` and
`RuleEngine::getConjunctViolations`.

---

**After the installer has stored the initial population, the database measures its tables again**
OK-43 · geldig · 2026-12-10 · herkomst: prototype#590, the measurement of transaction time for Ampersand#1802 (10 December 2026)

At the end of a reinstallation, after the transaction of the initial population and before the first
evaluation of all conjuncts, the application runs `ANALYZE TABLE` on every base table of its database.

Overwegingen:

1. The purpose is that the first transactions after an installation are planned for the tables as they
   are. MariaDB plans a query with the statistics a table had when it was opened. The installer opens
   every table empty and fills it in one transaction, so a join between two filled tables is planned as
   a join with an empty one, without an index, until the table is analysed or opened again.
2. Measured on a script with 500 requests in the initial population and the rules that the compiler adds
   for actors: the violation queries of all conjuncts took 1142 ms together, and 52 ms after
   `ANALYZE TABLE`; a new request took 2.6 s, and 0.13 s with this choice
   (`memorybank/actors-transaction-time/results.md`). A restart of the database gave
   the same plans as `ANALYZE TABLE`, and a prototype that grew to 400 requests one transaction at a time
   never had the slow plans.
3. The statistics that InnoDB keeps on disk were current within seconds of the installation
   (`mysql.innodb_table_stats`), and the plans stayed as they were. So the remedy is a statement of the
   application and not a setting of the database.
4. The cost is one statement at the end of an installation, which samples each table.
5. A transaction that stores a large population in a running prototype, such as an import, can leave the
   tables in the same state. That case is not measured; prototype#591 asks for the measurement.
6. Rejected: an index hint or another form of the queries in the compiler. The queries are planned well
   once the statistics are right, and a hint fixes the plan also where another plan is better.
7. Rejected: `FLUSH TABLES`. It asks the privilege RELOAD of the database user and closes the tables of
   every other application on the server.

Impact op de specificatie: none.

Impact in productie: an installation ends with `ANALYZE TABLE`, which the database user of the application
may run with the rights it has on its own tables. Views on tables of another context are left out.

Technisch: `StorageInterface::refreshStatistics`, implemented by `MysqlDB` and called in
`AmpersandApp::reinstall`.

---

**A write that the database refuses because it gives an atom of a product type the components of another atom is a violation of the identity rule, and its transaction rolls back**
OK-46 · geldig · 2026-12-30 · herkomst: prototype#631, Ampersand 7.0.0 (product types)

When MariaDB refuses a write with error 1062 on the index `identity_<table>` that the compiler puts over the
components of a product type, the write is not in the database, and the transaction holds a violation of the
identity rule that `concepts.json` names in the field `identityRule` of the product type. The violation is the
pair of the atom that the write was about and the atom that already has the same components. From then on the
ExecEngine repairs nothing and no conjunct is evaluated in that transaction. The transaction reports the refused
writes, and nothing else, as it reports a broken invariant, and rolls back, also with
`transactions.ignoreInvariantViolations` and in a transaction that defers its conjuncts.

Overwegingen:

1. The purpose is that a user who makes a duplicate reads the message of the identity rule, such as
   "Another Shortage has the same order and product.", where the database would give an error that names an
   index. A request to an interface gets HTTP 200 with `isCommitted: false`, as for any broken invariant, and
   an import gets 400, as for any import that does not commit.
2. The index refuses at the moment of the write, and the identity rule is checked when the transaction
   closes. Without the index two transactions that run at the same time could each add one of two equal rows,
   because neither sees the row of the other when it checks its rules. So the refusal stays, and the report
   follows from it.
3. The database cannot hold the refused row, so committing the rest of the transaction would store something
   else than what was asked. That is why a refused write rolls back even where a broken invariant may commit.
4. The other rules are not judged on a state without the refused write. Judged on it, a new shortage without its
   product also violated `TOT` of `product`, and the user read two messages for one mistake.
5. The other atom follows from a query on the table of the product type, over the columns of the components.
   Without an identity rule, without an open transaction, or without such an atom, the refusal stays the error
   of the database, so a defect elsewhere does not hide behind the message of a rule.
6. That query is a locking read (`LOCK IN SHARE MODE`). Under REPEATABLE READ a plain read sees the snapshot of
   the first read of the transaction, so it misses the row that a transaction running at the same time committed
   after it, and the duplicate would end as the error of the database. The spec of `test/projects/product-types`
   sends six requests for one pair at once and gets one commit and five reports; it passes without the lock as
   well, because those transactions read nothing before the refused write, so it does not show the case the lock
   is for.
7. Rejected: finding the identity rule by its source concept and a prefix of its name. A script may declare a
   second `IDENT` on the same concept, so that link is not unique; the compiler gives it in `identityRule`.
8. Rejected: an error of the API with the message of the rule. The frontend then shows a fault, where a
   rolled-back transaction with an invariant shows the user what to change.

Impact op de specificatie: none. A product type, `CONCEPT Shortage (order : Order, product : Product)`, gives
the relations, the identity rule and the index; `test/projects/product-types` guards the report.

Impact in productie: a prototype without product types behaves as before. In one with product types a
duplicate gives the message of the identity rule, and the database keeps its rows.

Technisch: `MysqlDB::doQuery` turns error 1062 on an index `identity_…` into a `DuplicateIdentityException`,
`MysqlDB::addLink` hands it to `MysqlDB::refuseDuplicate`, which finds the other atom and calls
`Transaction::refuseWrite`, and `Transaction::checkInvariantRules` reports the violation.
`Concept::getIdentityRule` and `Concept::getComponentRelations` read `identityRule` and `components` of
`concepts.json`.

---

**Every database connection writes as MariaDB 10.6 did: `innodb_snapshot_isolation` is OFF**
OK-36 · geldig · 2026-11-28 · herkomst: AmpersandTarski/prototype#555 (the move to MariaDB 12.3), the runs of `test/session-gc` on 27 November 2026, Stef Joosten (28 November 2026: "Je moet het gewoon oplossen!")

When `MysqlDB` opens its connection, it sets `innodb_snapshot_isolation = OFF` for that session, next to
`sql_mode`. A server that does not know the variable (error 1193) already behaves that way, and the connection
goes on.

Overwegingen:

1. The purpose is that concurrent requests keep succeeding on MariaDB 12.3 as they did on 10.6. From MariaDB 11.6
   on the variable is ON by default: a transaction that writes a row which another transaction changed after its
   snapshot gets error 1020, "Record has changed since last read". `MysqlConjunctCache::save` deletes and inserts
   the violations of a conjunct, and every new session rewrites the same conjuncts over `SESSION`, so six
   sessions that start together collide there.
2. Measured with `test/session-gc` (six concurrent sessions, races three times): 26 of 26 checks on 10.6.27,
   14 of 26 on 12.3.3 with 15 errors 1020 in the log, and 26 of 26 on 12.3.3 with the variable OFF.
3. In the framework the setting reaches every deployment, whichever compose file starts the database: the
   framework's own, FC5's, and the one that `ampersand deploy` generates, which runs 12.3 since Ampersand#1766.
4. The write semantics stay what every test has guarded on 10.6, including its weakness: under concurrency the
   last writer of a conjunct's violations wins, even when it computed them from an older snapshot. That is
   older than this choice; repairing it is a question of its own (#557).
5. Rejected: `--innodb-snapshot-isolation=OFF` in the `command` of every compose file. Each deployment then
   needs the flag, and a deployment without it fails only under concurrent load.
6. Rejected for now: retrying a request transaction on error 1020. It removes the stale write as well, but the
   framework has no retry of a whole request, and a retry must also replay the ExecEngine and the reply.
7. Rejected: the isolation level READ COMMITTED for every connection. It changes what every query of a
   transaction reads, far beyond the cache.

Impact op de specificatie: none.

Impact in productie: a prototype on MariaDB 11.6 or later stops returning a 500 when requests that start
sessions or change the same conjuncts arrive together. On 10.6 nothing changes.

---

**The framework builds the set-based statements for the rules of an `ENFORCE` statement from its own storage knowledge**
OK-39 · geldig · 2026-12-03 · herkomst: AmpersandTarski/Ampersand#1762, AmpersandTarski/Ampersand#1695

The compiler says of every rule that an `ENFORCE` statement generates which relation it maintains and whether its
violations are pairs to add or to remove (`enforce` in `rules.json`). The ExecEngine then repairs the rule in
`Relation::addLinksFromQueries` or `deleteLinksFromQueries`: it stores the union of the violation queries of the
rule's conjuncts in a temporary table, adds the atoms that the concepts of the relation do not hold yet with
`Atom::add`, and writes every table of the relation with one statement that `MysqlDB` builds from the table
information it already has. A relation with more than one plug, or a plug that is not `MysqlDB`, is repaired
pair by pair, and so is every rule when `execengine.setBasedEnforce` is false.

Overwegingen:

1. The purpose is that loading a model with a million derived pairs costs the time of its violation queries.
   Pair by pair, every violation went through PHP: a `Violation` object, the text `{EX} InsPair;r;A;a;B;b`,
   a split on `;`, an existence check of both atoms and one statement. With 128 MB of PHP memory the loop ran out
   of memory at 99,000 pairs, before the first pair was stored.
2. The framework already writes the pair-by-pair statements for every kind of storage: a table of its own, a
   column in the table of the source or the target, the tables of the members of a MULTITABLE union, the tables
   of restored generalisations, and the delta administration. The set-based statements follow the same cases,
   so the knowledge of the storage stays in one place.
3. The temporary table lets the violation query run once, before anything changes, and no statement reads the
   table it writes. The `UPDATE … JOIN` of a relation in a concept table finds the row of an atom only in the
   table that holds it, so a relation on a MULTITABLE union needs no choice of table per pair.
4. The missing atoms are added one by one through `Atom::add`, because an atom has up to three kinds of table and
   an `AtomEvent`. Usually none is missing, because the pairs come from a term over the population; a singleton
   in the term can bring a new atom.
5. The relation is marked as bulk-mutated in the delta administration, as `emptyRelation` does, so the conjuncts
   that read it are evaluated in full; the touched pairs are not recorded one by one.
6. No `LinkEvent` is dispatched for the pairs. No listener in this repository waits for one; a project that
   registers its own listener for such a relation sets `execengine.setBasedEnforce` to false.
7. Rejected: statements generated by the compiler, as the issue proposed. The compiler would have to repeat the
   cases of point 2, including restored generalisations of other databases and the delta tables, and the two
   copies would have to change together.
8. Rejected: fetching the violations into PHP and inserting them with multi-row statements. Every pair would
   still pass through PHP memory, which is what failed in point 1.

Impact op de specificatie: none. A rule of a compiler before v6.2.0 has no `enforce` field and is repaired pair
by pair.

Impact in productie: the ExecEngine fills and empties the relations of `ENFORCE` statements with one statement
per table. A project with a listener for `LinkEvent` on such a relation sets `execengine.setBasedEnforce: false`.

