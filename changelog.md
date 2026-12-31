# Changelog

We use [Semantic Versioning (https://semver.org/)](https://semver.org/)

Given a version number MAJOR.MINOR.PATCH, increment the:

1. MAJOR version when you make incompatible API changes,
2. MINOR version when you add functionality in a backwards compatible manner, and
3. PATCH version when you make backwards compatible bug fixes.

Additional labels for pre-release and build metadata are available as extensions to the MAJOR.MINOR.PATCH format. In our case this is e.g. `-rc.1`, `-rc.2`.

## v4.2.0 (31 December 2026)

This release bundles Ampersand 7.2.0.

* **A session gets the signals that are meant for it (prototype#639).** In a script that names `Actor` or
  `Violation`, compiler 7.2.0 gives each process rule its violation type in `rules.json`, and its term decides which
  session sees which violation. The framework now evaluates every rule with a violation type for every session.
  A session with an actor gets the violations that lie with its actor, also of a rule that no role maintains, and
  those that lie with its active role. A session without an actor gets only the violations that arose in it,
  whichever role is active, so with the door off the work of a role reaches no session of such a script. A session
  with an actor that causes a violation gets no signal of it unless the violation lies with that session. A script
  without `Actor` or `Violation` keeps the signals of the rules that its active role maintains.
* The new test projects `notify-per-session` (door on) and `notify-per-session-off` (door off) guard this, and
  `signal-without-role` now checks that the approver gets the signal of his request and another actor does not.
* A session that maintains no rule reads its notifications in about 15 ms more than in v4.1.0 (51–54 against 36–37 ms), measured with 100
  requests of 30 steps.

## v4.1.0 (31 December 2026)

This release bundles Ampersand 7.1.0.

* **A rule that no role maintains can be a process rule.** In 7.1.0 a statement `SIGNAL r TO <term>` makes r a process
  rule, also when no role maintains it. A violation of r lies with the actors that the term gives, and the invariant
  `PrototypeContext.actorFor<R>` refuses a transaction after which a violation would lie with nobody. The new test
  project `signal-without-role` guards this: an installation that judges the invariants succeeds, a violation lies
  with its approver and with no role, and a request without an approver is refused with the message of that invariant.
  A session does not yet get the signals of such a rule, also not the session of the actor it lies with (prototype#639).
  With the candidate of the new compiler, 26 of the other 36 test projects pass, `ifc45` stays a known red (#415), and
  9 have no spec; `signal-without-role`, `actors` and `product-types` pass with the image of v7.1.0.

## v4.0.1 (30 December 2026)

This release bundles Ampersand 7.0.1.
* **A name in a script holds no underscore again.** Ampersand 7.0.0 allowed an underscore in every name; 7.0.1
  refuses a name such as `order_line` with "The name … holds an underscore, and a name in a script holds none."
  The violation type `VIOL_<rule>` is the only exception. A name that the compiler makes keeps its underscore in
  the generated files, such as the identity rule `identity_Shortage`. Of the 36 test projects, 26 pass with the new
  compiler, `ifc45` stays a known red (#415), and 9 have no spec; none of them uses an underscore in a name.
  The refusal of `_AND` now concerns only a rule whose name starts with AND, such as the violation type
  `VIOL_ANDgate`; prototype#633 stays open for it.

## v4.0.0 (30 December 2026)

This release bundles Ampersand 7.0.0. A script without product types and without actors compiles and runs as
with v3.4.1. Of the 36 test projects, 26 pass with the new compiler, `actors` and `product-types` among them;
`ifc45` stays a known red (#415), and 9 have no spec.

* **Product types (prototype#631, OK-46).** A script can declare `CONCEPT Shortage (order : Order, product : Product)`.
  The compiler puts a unique index over the components in the database, so the database refuses a second row with
  the same components, also between two transactions that run at the same time. The framework reports such a refusal
  as a violation of the identity rule of the product type, with its message ("Another Shortage has the same order
  and product."), and rolls the transaction back. A request to an interface answers 200 with `isCommitted: false`,
  an import answers 400, as for any broken invariant; until now the user got HTTP 500 with the error of the database.
  The test project `product-types` guards this.
* **Actors in the language of Ampersand 7.0.0 (prototype#632, OK-41, OK-42).** The concept of actors is `Actor`,
  with `sessionActor[SESSION*Actor]`, `isUser[Actor*Actor]` and `actorRoles[Actor*PrototypeContext.Role]`.
  A violation lies with the roles that maintain its rule, unless `SIGNAL <rule> TO <term>` places it with actors,
  and a user who takes it has it alone. A script with actors for Ampersand 6.7 up to 6.10 (`ACTOR`, `VIOLATION OF r`,
  `ROLE R MAINTAINS r TO <term>`) needs `scripts/signal-and-violation-types.py` of the compiler, and an interface
  that names the work basket of a rule needs to name what lies with the role instead, such as
  `"_SESSION";PrototypeContext.sessionActiveRoles;liesWith[Violation*PrototypeContext.Role]~;I[VIOL_approved]`.
  The test project `actors` is rewritten in that language.
* **A concept with `_AND` in its name is refused by the compiler.** The ExecEngine splits an atom at `_AND`, and since
  7.0.0 a name may contain an underscore. With `core.concept.prefixAtomIdWithConceptName` on, an atom of a concept such
  as `VIOL_ANDgate`, the violation type of a rule `ANDgate` in a script with actors, would be split, so the compiler
  refuses the concept and asks for a rule name that does not start with AND. prototype#633 is about removing the split.

## v3.4.1 (28 December 2026)

* **A cleanup of the meta population keeps the access that the model defines (prototype#625).**
  In v3.3.8, v3.3.9 and v3.4.0 the call `admin/installer/metapopulation/cleanup` removed every pair of `ifcRoles`,
  `isPublic` and `isAPI`, also the pairs of the model, so that every interface answered 403 until an import of
  `populations.json`. On the Artefactenkaart, a model with 180 interfaces, 188, 168 and 87 pairs went to 0.
  The cleanup compares the database with the meta population of the model, and that population was empty:
  the framework looked for the concepts and relations of `PrototypeContext` by label, where it knows them by name.
  The meta population is now the part of `populations.json` in the namespace `PrototypeContext` (OK-45).
  Three calls change with it:
  * `admin/installer/metapopulation/install` imports the roles, the interfaces, their labels and their access.
    It imported nothing, so an application needed an import of `populations.json` after it.
  * `admin/installer?defaultPop=false` installs an application with its roles and access, without the population
    of the script. On the test project it answered 500.
  * `admin/utils/regenerate-all-atom-ids` skips the roles and the interfaces, as its code intends. It gave them
    new atom ids, after which a session got 403 on the interface of its role.

  An application that calls the cleanup, the install and an import of `populations.json` ends in the same state
  as before. The test project `stale-interface-access` guards all of this.

  For the writer of an extension in PHP: `Relation::getSignature()` returns the signature of the compiler, with
  the names of the concepts (`PrototypeContext.ifcRoles[PrototypeContext.Interface*PrototypeContext.Role]`); it
  returned their labels. For a model whose concepts have no label of their own the two are the same. The constants
  `ProtoContext::CONCEPTS` and `ProtoContext::RELATIONS` are gone; `ProtoContext::containsConcept` and
  `containsRelation` answer the same question.

## v3.4.0 (28 December 2026)

* **The image is built with compiler v6.10.1** (`COMPILER_IMAGE=ampersandtarski/ampersand:v6.10.1`), up from v6.7.4.
  The four compiler releases in between serve the Atlas of RAP, which edits a script through `ampersand serve`
  (Ampersand#1781). `showP` now writes a script in the order in which it was written; FormalAmpersand has a sort key
  for every place in a script (`FormalAmpersand.sortKey`), and the origins of patterns, concept definitions and
  classifications; and the twin of `ampersand serve` keeps the user's script, so an edit of the Atlas changes only
  the text of the element it concerns. The lexer counts an escaped quote `\"` as two columns, so a column in a
  message of the compiler after such a quote is one lower than before. A generated prototype behaves as before:
  the regression set of the framework passes (35 projects, 0 failed, ifc45 known red as before).

## v3.3.9 (28 December 2026)

* **The restoration of classifications no longer makes a request wait for a transaction that adds an atom
  (prototype#621).** With a
  specialisation in a table of its own (`REPRESENT … TYPE MULTITABLE`, or a concept of another context), every
  request, also a GET, stores the atoms of the specialisation that the table of the generalisation lacks when it
  sets up its session. It did so with an `INSERT … SELECT`, which under REPEATABLE READ waits for a transaction
  that added an atom of the specialisation and is still open. On the design ledger of LightBrain a PATCH that made
  one new artefact took 94 s, and every GET in that time answered HTTP 500 after 50 s, the lock wait timeout of
  MariaDB (Werkplaats#382). The application now reads the missing atoms with a plain `SELECT`, which takes no
  locks, and inserts only those (OK-44). A transaction that makes an atom takes as long as before; prototype#622
  is about that time. The test project `reader-during-write` guards it.

## v3.3.8 (28 December 2026)

* **An install of the meta population removes the access that an earlier model granted (prototype#599).** A model
  that narrowed the roles of an interface, or made a public interface private, left the old pairs in `ifcRoles` and
  `isPublic` after `admin/installer/metapopulation/cleanup` and `metapopulation/install`, because the import adds
  pairs and removes none. A session without the new role could still use the interface (Werkplaats#350). The cleanup
  now removes, for every interface that remains, the pairs in `ifcRoles`, `isPublic` and `isAPI` that the model no
  longer defines. The model is the only source of these pairs, so a pair added at runtime is removed as well.
  The cleanup call now answers with an error when its transaction is rolled back, as the install call already did.
  The test project `stale-interface-access` guards it.

## v3.3.7 (27 December 2026)

* **The image is built with compiler v6.7.4** (`COMPILER_IMAGE=ampersandtarski/ampersand:v6.7.4`). A rule with a union
  on the left of `|-`, such as `RULE ab : a \/ b |- c`, got a false warning about a Cartesian product, and its
  violation query enumerated all pairs of `V[A*B]`. The compiler now normalises the violations to `(a \/ b) - c`,
  which the SQL generator computes as an anti-join, so the warning goes and the query no longer reads `V`
  (Ampersand#1814). The violations are the same pairs, so the framework changes nothing else.
* **Static analysis:** two type annotations that Phan 6.1.0 rejects are corrected (prototype#612); no runtime
  behaviour changes.
* **Dependencies:** `firebase/php-jwt` 7.3.1 in the backend (prototype#613), and `postcss-selector-parser` 7.2.1,
  `http-cache-semantics` 4.3.0 and `axios` 1.23.0 in the frontend (prototype#617, #615 and #616).

## v3.3.6 (23 December 2026)

* **The menu of an open tab follows a rollout after one reload (Werkplaats#201).** The menu was stored in the
  session storage of the tab under `menuItems`, and every later build used that copy, although it fetched
  `app/navbar` anyway. Session storage survives a reload and a new login in the same tab, so a tab opened before a
  rollout kept showing menu items of the previous version: on the LightBrain ledger Stef saw the item Design issues
  days after it was renamed, with a link to a route that no longer existed. The menu is now built from the navbar
  answer of each load and is no longer stored; a copy that an earlier version left in a tab is ignored.
  `docs/reference-material/cookies-and-browser-storage.md` lists two items in session storage instead of three.
  Guarded by `frontend/src/app/layout/app.menu.component.spec.ts` and `test/projects/privacy-and-cookies`.

## v3.3.5 (17 December 2026)

* **The image is built with compiler v6.7.3** (`COMPILER_IMAGE=ampersandtarski/ampersand:v6.7.3`). With `CLASSIFY B ISA A`
  and `REPRESENT A TYPE MULTITABLE`, the compiler wrote SQL for `I[A] /\ I[B]` that read a column `B` in the table of
  `A`, so a rule or `ENFORCE` with such an intersection stopped at run time with `Unknown column 'B' in 'WHERE'`
  (Ampersand#1812). The framework did not compensate for this fault, so nothing else changes.
* **Dependencies:** `slim/slim` 3.13.2, `open-telemetry/sdk` 1.19.0, `open-telemetry/exporter-otlp` 1.7.0 and
  `firebase/php-jwt` 7.3.0 in the backend (prototype#605), and `semver` 7.8.6 in the tests (prototype#608).

## v3.3.4 (15 December 2026)

* **A DATETIME keeps its time of day (prototype#602).** Excel keeps a date and time as a number of days, with the
  time as the fraction. The spreadsheet import cast that number to an integer, so a cell with 21-12-2026 10:45
  became the atom `2026-12-21T00:00:00Z`. The import now keeps the fraction, rounded to whole seconds, as the
  compiler's own reader does from v6.7.2. The input field of a DATETIME offered only a day and read the atom's
  text without its time: it now shows and accepts hours, minutes and seconds in the browser's time zone, keeps the
  time when another day is picked, and stores the moment as an instant in UTC. A field for a new value of a
  non-UNI relation adds the value when its panel closes, after the day and the time are chosen, and a list of
  DATETIME values shows each time in the browser's zone. Guarded by `test/projects/datetime-time` and
  `test/unit/ExcelImporterMultiValueTest.php`.
* **The image is built with compiler v6.7.2** (`COMPILER_IMAGE=ampersandtarski/ampersand:v6.7.2`). The compiler
  told two DATETIME atoms on one day apart by their date only, and wrote the initial population of a DATETIME as
  midnight (Ampersand#1809).

## v3.3.3 (13 December 2026)

* **Concurrent requests that each start a session no longer deadlock (prototype#600, prototype#589).** A script with a bearer token
  sends no cookie, so each of its requests starts a session. Since v3.1.0 the ExecEngine fills the relation of an
  `ENFORCE` statement through a temporary table made with `CREATE TABLE … AS SELECT` (Ampersand#1762). Under
  REPEATABLE READ that statement puts a shared lock on every row it reads, and the built-in `ENFORCE` that allows
  `Anonymous` to every session reads every row of `SESSION`, while each request holds a lock on the row of its own
  new session. On the LightBrain map 23 of 106 requests in five minutes failed with MySQL error 1213 or 1205. The
  ExecEngine now reads those pairs with a plain `SELECT`, which takes no locks, and writes them in the temporary
  table itself. With the door on, a session that gets its actor also no longer rewrites the actor and its `isUser`
  pair when they are stored already, so the requests of one client no longer wait for each other on the row of
  their actor. Guarded by `test/projects/actors`: 48 concurrent requests of one client without a cookie, of which
  26 to 33 failed with error 1213 on v3.3.2.

## v3.3.2 (12 December 2026)

* **A search result gets the most specific concept of its atom (prototype#597).** A relation is often declared on a
  generalisation, such as `naam[Artefact*Naam]`, while its atoms live in specialisations, such as `Bewering`. Until
  now a match in `naam` for an atom of `Bewering` was shown under `Artefact`, with only the interface on `Artefact`.
  It is now shown under `Bewering`, with the interfaces on `Bewering`; a concept without an interface of its own
  still offers those of its nearest generalisation (prototype#578). A relation on a concept that no interface opens
  is now searched when one of its specialisations has an interface, and an atom that no interface of the session
  opens is left out per result. Guarded by `test/projects/search-most-specific`.

## v3.3.1 (12 December 2026)

* **The image is built with compiler v6.7.1** (`COMPILER_IMAGE=ampersandtarski/ampersand:v6.7.1`, prototype#595).
  A script with actors, which writes `TO` after `MAINTAINS` or declares a relation with `RECORDS`, may now name a
  relation of `PrototypeContext` in a rule, such as `PrototypeContext.isAPI`; with compiler v6.7.0 the compiler
  stopped on such a script with `Undeclared relation ifcConcept` (Ampersand#1807). The same holds for a context
  that assigns an invariant of an included context to a role, when that invariant names a relation of
  `PrototypeContext`. For every other script the compiler generates the same application as v6.7.0, and the
  framework itself is the same as in v3.3.0.

## v3.3.0 (10 December 2026)

* **The image is built with compiler v6.7.0** (`COMPILER_IMAGE=ampersandtarski/ampersand:v6.7.0`), which brings
  actors and work baskets (Ampersand#1802). Since compiler v6.4.0 a declared name holds no dot, so a script that
  declares a name such as `aap.Person` needs another name; the regression project `project-administration` was
  rewritten for it.
* **With the door on, a session has the actor of its visitor (prototype#590, OK-41).** A script that names `ACTOR`
  or `VIOLATION` lets every violation of a process rule lie with one actor: the user who caused it, a colleague
  who was given the work, or a work basket. The door tells such a script who the session is. The subject of the
  visitor is the claim `sub` of a bearer token, or the header of the new setting `session.door.userHeader`
  (default `X-Auth-Request-User`) of a trusted proxy. A visitor with a subject and a role of the script gets one
  atom of `ACTOR`, an identifier that follows from the subject, in `sessionActor`, `isUser` and `actorRoles`. A
  script that declares an API with the name `ActorClaims` gets the claims of the visitor in the fields whose
  labels name them; the new setting `session.door.claimHeaders` says in which headers a proxy passes claims. A
  token wins over headers that say something else. With the door off, and in a script without `ACTOR`, nothing
  changes. `docs/reference-material/the-door.md` describes it; the regression project `actors` and
  `test/unit/DoorTest.php` guard it.
* **A rule over `"_SESSION"` is evaluated for the session that asks (OK-42).** The violations of a conjunct whose
  query names the session are no longer kept in the cache that all sessions share, so the signal of work that lies
  with one user does not reach another. A script that already had such a rule now gets the violations of the
  session that asks. On the regression project `actors` a read of the notifications takes 20 ms with and without
  this change; the cost grows with the population of such a rule, because its query runs at every read.
* **An installation ends with `ANALYZE TABLE` on every table (OK-43).** MariaDB planned the queries after an
  installation for the empty tables it had opened, so a prototype with a large initial population was slow until
  the database was restarted. On a script with 500 requests and the rules for actors, a new request took 2.6 s
  and now takes 0.11 s.
* **What actors cost.** The rules that the compiler adds for actors are evaluated in every transaction, and their
  cost grows with the number of open violations of process rules. On a script of purchase requests with two
  approval steps, with 4,000 open violations, a new request takes 0.27 s with actors and 0.04 s without, an
  approval 0.19 s against 0.05 s, and a read of the notifications 70 ms against 24 ms. Installing takes 3 to 8 ms
  for every violation of a process rule in the initial population (19 s against 5 s for 4,000), so an initial
  population with tens of thousands of them takes minutes. `memorybank/actors-transaction-time/` holds the
  scripts and `results.md` the measurements.
* `test/run-regression.sh` compiles a project with the compiler of the host when `REG_HOST_COMPILER` names one,
  so that a change of the compiler is tested against the framework before the compiler is released.

## v3.2.0 (4 December 2026)

* **A full-text search result offers only the interfaces on the most specific concepts that can open it
  (prototype#578).** With `CLASSIFY B ISA A`, a result of concept `B` used to offer a button for the interface on
  `A` next to the one on `B`, though both open the same atom and the one on `A` shows only the general part. Now
  `_ifcs_` of a search result leaves out an interface when another one in the list is on a strict specialisation of
  its source concept. Interfaces on the same concept all stay, and a concept without an interface of its own keeps
  those of its nearest generalisation. The authorisation of the search and `getInterfacesToReadConcept` are
  unchanged. The regression project `search-most-specific` guards this.

## v3.1.0 (3 December 2026)

* **The image is built with compiler v6.3.0** (`COMPILER_IMAGE=ampersandtarski/ampersand:v6.3.0`), so that the
  rules of an `ENFORCE` statement carry the field `enforce` that the set-based repair reads.
* **The ExecEngine repairs the rules of an `ENFORCE` statement with one SQL statement per table instead of one
  `InsPair` or `DelPair` per pair (Ampersand#1762).** A compiler from v6.3.0 on says in `rules.json` which
  relation such a rule maintains and whether its violations are pairs to add or to remove. The ExecEngine then
  stores the union of the rule's violation queries in a temporary table, adds the atoms that do not exist yet,
  and fills or empties every table of the relation in one statement, so the work is that of the queries and no
  longer of the number of pairs. No violation text is parsed, so an atom with a `;` no longer breaks the call
  (prototype#427, for the rules of `ENFORCE` only). On the minimal script of the issue, with 199,000 pairs, the
  ExecEngine took 14 s instead of 27 s, and with 128 MB of PHP memory the pair-by-pair way ran out of memory
  where the new way did not; most of the 14 s is the violation query of the rule that removes pairs. A rule of
  an older compiler, or a relation with more than one plug, is repaired pair by pair as before, and so is every
  rule when the new setting `execengine.setBasedEnforce` is false. The set-based way dispatches no `LinkEvent`
  for those pairs (OK-39). The relation report (`GET /api/v1/admin/report/relations`) shows the new field
  `maintainedByEnforce` of `relations.json` (Ampersand#1695).

## v3.0.1 (2 December 2026)

* **The compiler in the image writes a message with a non-ASCII character (Ampersand#1747).** The image
  had no locale, so `ampersand` stopped with `hPutChar: invalid argument` and exit code 1 as soon as a
  warning contained a character such as é; a rule named `"Eén regel"` broke `RUN ampersand proto` in the
  Dockerfile of a project, as FC5 found. The image now sets `LANG=C.UTF-8`. The new regression project
  `non-ascii-names` compiles such a rule and checks that the é reaches `rules.json`.

## v3.0.0 (1 December 2026)

* **Ships with Ampersand compiler v6.1.1, and accepts no compiler below 6.1.1 (`compiler-version.txt`).**
  This is a major release, because a script in the syntax of Ampersand 5 no longer compiles on this image.
  Ampersand 6 changes the syntax of interfaces: an interface stands outside every `CONTEXT` block, and its
  declaration is separate from its use, `INTERFACE Plots ON Garden FOR Volunteer`. A script with an interface
  inside a block no longer compiles, so every project that builds on this image rewrites its scripts once with
  `scripts/interfaces-outside-contexts.py` from the Ampersand repository. That script rewrote the
  126 interfaces in the 30 scripts of this repository. A project that pins an older image in its Dockerfile,
  such as FC5, keeps working until it moves to this one.
* **A system that `ampersand deploy` generates runs on this image, front-ends included.** Ampersand 6 writes a
  compose file with an application per database, a web server per `FRONTEND` statement that serves the
  interfaces of that front-end and passes `/api/` on to its back-end, and a database user per back-end with
  the rights of what its context reads and writes (`db-init/01-grants.sh`). The generated Dockerfiles build on
  the image that `FRAMEWORK_IMAGE` names, `ampersandtarski/prototype-framework:latest` by default.
  `test/multi-context/run-deployment.sh` now builds and checks the front-ends as well: each serves its
  interfaces, answers a route of the application with its index, and keeps one session over two requests
  through its proxy. The new scenario `frontends` has two back-ends, two front-ends and a role hierarchy, and
  checks which interfaces each front-end contains and what each database user may read and write.
* **A front-end shows a link to an interface only when it contains that interface (OK-37).** The back-end lists
  every interface of the session's active roles, and a front-end of a system contains only those of its own
  roles. A menu item, a button under "New" and a link in the dropdown of an atom no longer point to a route
  that the front-end lacks; before, the menu item had no target and the link led to `/`.
* **An application restores only the classifications that a context on its own database states (OK-38,
  Ampersand#1776).** It stores every atom of a concept in the table of a generalization of another context
  only for the generalizations that `concepts.json` lists under `restoredGeneralizations`, which compiler 6.1.1
  writes. Before, it did so for every generalization, also for a classification between two concepts of a
  database that it only reads; under the database user of `ampersand deploy` the installation of such an
  application answered 500, as in the scenario `shared-database`. In a script of one context nothing changes.

## v2.26.0 (1 December 2026)

* **The framework expects MariaDB 12.3 (#555).** Every compose file and test stack of the framework
  runs `mariadb:12.3`, the long-term-support release, maintained until 2029; MariaDB 10.6 left
  community maintenance on 6 July 2026. On 10.6 and 10.11 a join with a materialised union or
  intersection of relation columns ran without an index, because a pair of `VARCHAR(255)` columns in
  UTF8MB4 is 2044 bytes and those versions index a materialised key of at most 1000 bytes; the same
  intersection took 3.2 s there and 0.22 to 0.36 s from 11.4 on (Ampersand#1763).
  The images since MariaDB 11.0 have no `mysql`, `mysqladmin` or `mysqldump`, so every command
  inside a database container now uses `mariadb`, `mariadb-admin` and `mariadb-dump`.
  A prototype with an existing database volume keeps its data: the database service sets
  `MARIADB_AUTO_UPGRADE=1`, and the entrypoint upgrades a volume made by an older MariaDB when it
  starts. That upgrade is one way, so a dump with `mariadb-dump` before the first start under 12.3 is
  the way back. A compose file of your own needs the new image and that variable; a healthcheck or script
  that calls `mysqladmin` or `mysql` inside the database container needs the new names.
* **Concurrent requests succeed on MariaDB 11.6 and later (OK-36).** Every database connection of the
  framework sets `innodb_snapshot_isolation = OFF`, which is the default up to MariaDB 11.5. With it ON,
  requests that start sessions together rewrote the same rows of `__conj_violation_cache__` and got error
  1020 as a 500; `test/session-gc` passed 14 of 26 checks on 12.3 that way, and passes 26 of 26 now.

## v2.25.0 (20 November 2026)

* **A Markdown text is edited in its formatted form (OK-35, #538).** Where a `Concept-<name>.html`
  shows a text with `app-atomic-markup` in `MARKDOWN` or `GFM`, with update rights and one text in the
  field, the field is a WYSIWYG editor (Milkdown): a person types bold, a list or a heading in the
  formatted text instead of the Markdown characters. The editor saves when the field is left, and only
  after a change. The stored text then changes in the lines the person edited, so a regular expression
  such as `-toets\.(py|sh)$` in an untouched paragraph keeps its backslash; where the editor joined
  lines around the edit, or the merge would change the meaning, more of the text takes the editor's
  spelling. It renders no formulas. A text in `HTML`, `LATEX` or `TEXT`, a field with more texts, and
  every text in a `BOX <MARKUP>` keep what they had. Milkdown loads only on a page that shows an editor.
* **A Markdown link or image with an unsafe URL is drawn empty (OK-35)**, in the editor and in the
  reading mode alike, also in an existing `BOX <MARKUP>`. Only a URL without a scheme or with `http:`,
  `https:`, `mailto:` or `tel:` passes, so a `data:` URL, which Angular's sanitiser lets through, and a
  scheme hidden in a character reference such as `&#106;avascript:` no longer reach the page. A URL into
  `api/v1/admin` is drawn empty too, because an image would call those routes for everyone who opens the
  text; #548 proposes POST for the routes that change the application.
* **Dependencies:** `phpoffice/phpspreadsheet` 1.30.8, `open-telemetry/sdk` 1.16.1 and
  `open-telemetry/exporter-otlp` 1.5.0 in the backend; `lodash` 4.18.1, `node-forge` 1.4.3,
  `follow-redirects` 1.16.2 and `systeminformation` in the frontend. These reached `main` after v2.24.0,
  and v2.25.0 is the first image that holds them.

## v2.24.0 (3 November 2026)

* **A prototype can take its roles from an identity service in front of it (the door, OK-32).** With
  `session.door: proxy` (environment variable `AMPERSAND_DOOR=proxy`) every request gets the roles it
  presents: a person through the groups header that a proxy such as oauth2-proxy passes on
  (`X-Auth-Request-Groups`), a machine through a bearer token that the framework checks itself against the
  keys of the identity service (`AMPERSAND_DOOR_TOKEN_ISSUER`, `AMPERSAND_DOOR_TOKEN_AUDIENCE`). Only roles
  that the script declares count, never ExecEngine or SYSTEM, and a role taken away is gone at the next
  request. This lets a prototype run on the internet behind passkeys for people and tokens for machines,
  without passwords and without SIAM. Off by default; nothing changes for a prototype that does not set it.
  `test/projects/door` and `test/unit/DoorTest.php` guard it.
* **Apache passes the `Authorization` header to PHP**, so that a bearer token reaches the framework
  (`apache-conf/.htaccess` and `docker/apache/000-default.conf`).
* **A regression project can set its own environment** in `test/projects/<project>/regression.vars`.
* **The role synchroniser makes Pocket ID know the roles of the script (OK-33).** After a deployment,
  `php /var/www/backend/bin/door-sync-roles.php` adds a group per role, the API of the prototype and a
  permission per role, so that an administrator can give every role to a person or a machine without
  typing its name. It removes nothing, and `--dry-run` says what it would do. A role whose name is not an
  OAuth scope token, such as `Coördinator`, gets a group and no permission: people can have it, machines
  cannot. `test/unit/DoorRoleSyncTest.php` guards it.
* **Access can follow every allowed role instead of the one active role (OK-34).** A script names an
  interface that lists the accessible interfaces in `rbac.accessibleInterfacesIfcId`, now also settable as
  `AMPERSAND_ACCESSIBLE_INTERFACES_IFC`. With the interface in OK-34, a person with two roles opens both
  without switching, a machine role reaches only the interfaces that name it, and a prototype with the door
  off stays open whichever role is active. `test/projects/door-access` and `door-access-off` guard it.

## v2.23.0 (3 November 2026)

* **A detail screen can show its blocks as tabs, without empty tabs.** With
  `BOX<TABS hideSubOnNoRecords>` a tab disappears when its group, a FORM box on `I`, has no
  field with a value or a field the user may fill: empty in the same sense in which a FORM
  leaves a group out. A tab whose box says `showOnNoRecords` stays. Before, a tab holding a
  group always appeared, also when the group was empty, because the record of a group is never
  empty itself. The FORM and TABS share this notion of empty in one class (`RecordFields`).
  Regression: `test/projects/form-groups`.

## v2.22.0 (2 November 2026)

* **The bundled compiler is Ampersand v5.15.0**, whose `PrototypeContext` says of each interface on
  which concept it opens and whether it, or a box inside it, can create, update or delete
  ([Ampersand#1756](https://github.com/AmpersandTarski/Ampersand/pull/1756)). A script can read
  that in a signal rule, for instance to report an atom that has to be editable while no screen
  allows it. A database kept across this release needs its metapopulation installed again.
* **A regression project guards rights that differ per atom.** `test/projects/box-guarded-edit`
  measures, in the browser and over the API, that a box whose term selects atoms offers its U and D
  for those atoms only, and is empty for any other atom. The term ends on `I[Concept]` outside the
  intersection, `(I[Choice] /\ homeHere);I[Choice]`: the compiler drops the identity from
  `I[Choice];homeHere;I[Choice]`, and the box then has the target of the generalisation, so a write
  to a field of `Choice` is refused.

## v2.21.0 (30 October 2026)

* **The bundled compiler is Ampersand v5.13.0**, which carries `--derived-views`, `--foreign-keys` and
  `--schema-views` of [Ampersand#1744](https://github.com/AmpersandTarski/Ampersand/issues/1744).
* **Deleting an atom removes its links first, and a refusal by a foreign key tells the user that
  the fault is not theirs (DesignChoices OK-31).** The compiler option `--foreign-keys` of Ampersand
  ([Ampersand#1744](https://github.com/AmpersandTarski/Ampersand/issues/1744)) puts a foreign key on
  every column that holds an atom. MariaDB checks it at every statement, and deleting an atom
  deleted the atom before its links, so every deletion of an atom with a link failed with error
  1451. The links now go first. A refused reference (error 1451 or 1452) becomes a
  `DatabaseGuardException`: status 500 with the message "The database refused a change that this
  application should never make. This is a fault in the application, not in what you did. Please
  report it to the supplier of the application, with the time of this message." A view of a derived
  relation is read with `DISTINCT`, because the compiler leaves it out of the view.
* **A derived relation that the compiler generates as a database view is read and never written
  (DesignChoices OK-30).** Compiler option `--derived-views` of Ampersand
  ([Ampersand#1744](https://github.com/AmpersandTarski/Ampersand/issues/1744)) turns an
  `ENFORCE r := term` into a `CREATE VIEW` instead of a table that the ExecEngine maintains, and
  says so in the new field `storage` (`"view"`) of `relations.json`. The framework reads such a
  relation as it reads a table. Deleting an atom and merging two atoms used to write to every
  relation of the atom's concept, which the database refuses on a view; they now pass a view by,
  because its pairs follow the relations its definition reads. A direct write to a view, from an
  interface, an `{EX} InsPair` or `DelPair`, or an import, is refused with a message that names the
  relation and the way out. A `relations.json` without the field, from any earlier compiler, is read
  as before. The bundled compiler v5.13.0 emits the field; the regression project does not use
  `--derived-views` yet.

## v2.20.1 (23 October 2026)

* **The navigation menu shows its root once, also after refreshes that overlap (#511).**
  Two quick clicks on the admin switch, or a role switch while the menu was still loading, used to
  give the menu a second "Main menu" and a second "New" section, which session storage then kept
  across reloads; four clicks gave four. The menu now builds once per refresh: an answer that a newer
  refresh overtook is dropped, and the menu appears only when it is complete. It also reads the "New"
  buttons from the same navbar answer, so a page load asks the backend for the navbar one time less.
  `MenuService` no longer offers `getAddButtons()` and `getMenuItems()`; nothing in the framework
  called the second, and `getNavbar()` gives both. `app.menu.component.spec.ts` guards the menu.

## v2.20.0 (23 October 2026)

* **A column header of BOX\<FACETS\> names the specialization its shown rows share (OK-29, Ampersand#1702).**
  When the label of a column is the name of its target concept, and the facets leave only atoms
  of one specialization of that concept, the header names that specialization: with
  `CLASSIFY Claim ISA Artefact`, the column `"Artefact" : I` reads *Claim* once only claims pass,
  and *Artefact* again when the selection is cleared. For such a column of BOX\<FACETS\> the backend adds
  `_concepts_` to each atom in the JSON, the specializations it belongs to with the most specific
  first, in every storage layout (one wide table, `MULTITABLE`, a union concept). It reads the
  population of each specialization once per request. Every other field gets the JSON it got
  before. The regression project `specialization-header` guards it.

## v2.19.0 (22 October 2026)

* **Contexts can share a database (compiler v5.12.0, Ampersand PR #1733).**
  The compiler image in `Dockerfile` and `dev.Dockerfile` is `ampersandtarski/ampersand:v5.12.0`.
  With `CONTEXT A NAMED Kaart INCLUDES B NAMED Kaart` two contexts land on one database, which has
  one application: that of the context which includes the other. `ampersand deploy` writes one
  service per database, named after the database (`Kurk_1` gives `kurk1`), and the keys of
  `AMPERSAND_CONTEXT_DBNAMES` and of the placeholder `{{db:<name>}}` in `database.sql` are the names
  of the databases in the model instead of the labels of the contexts. The scenario
  `shared-database` in `test/multi-context` runs a school and its library on one database, read by
  a town on a database of its own; the scenario `migration` uses the new service names.
* **Deleting an atom leaves the tables of another database alone.**
  The application recognises a table of another context as a view in its database
  (`information_schema.TABLES`), and no longer by the prefix of the name of the table. The prefix
  rule fails with compiler v5.12.0, because the keys of `AMPERSAND_CONTEXT_DBNAMES` became
  database names: framework v2.18.0 with compiler v5.12.0 deletes the row of an atom from the
  table of a specialisation in another database, when its database user has the right to. The
  constraint in `compiler-version.txt` stays `>=5.11.0 <6.0.0`, because the fix works with both.

## v2.18.1 (22 October 2026)

* **PHP 8.3.36, against the remote code execution of CVE-2026-109618 and CVE-2026-109619.**
  The image is built on `php:8.3.36-apache-bookworm`, with PHP 8.3.36, which php.net released on
  21 October 2026 against two critical leaks in PHP itself. The Dockerfile now pins the PHP patch
  release instead of following the floating tag `php:8.3-apache-bookworm` (OK-28). The security advisory of php.net
  names Apache with mod_php, the way this framework runs, among the installations at greatest risk:
  an unauthenticated request can run code before the application does. The PHP code of the
  framework is the same as in v2.18.0; a project upgrades by raising `PROTOTYPE_FRAMEWORK_VERSION` and
  rebuilding.

## v2.18.0 (13 October 2026)

* **A concept hierarchy stored in several tables (compiler v5.11.0, Ampersand issue #1716).**
  A concept marked `REPRESENT ... TYPE MULTITABLE` has its direct specialisations stored in
  tables of their own, so an atom has a row in the table of its own concept and in the table
  of each generalisation that is stored apart. The compiler lists those tables under
  `conceptTables` in `concepts.json`; `addAtom` inserts the atom in every one of them,
  `deleteAtom` deletes it from them and from the tables of the concept's specialisations, and
  `removeAtom` deletes the row of a specialisation that keys its own table. A concept declared
  as the union of its members (`CLASSIFY C IS A \/ B` with the mark) has no table of its own:
  `allAtomsQuery` in `concepts.json` lists its atoms, and a relation declared on it is stored
  in the table of each member, listed under `mysqlTables` in `relations.json`; `addLink` and
  `deleteLink` write such a pair in the table that holds its atom, and `getAllLinks`,
  `linkExists`, `deleteAllLinks` and `emptyRelation` cover every table. `MULTITABLE` is a new
  value of `TType`, treated as `OBJECT`. The compiler constraint is now `>=5.11.0 <6.0.0`,
  because the new fields carry the layout; a model without the mark behaves as before.

## v2.17.0 (11 October 2026)

* **A transactional screen for one record returns to where the user came from, after SAVE and
  after CANCEL.** A transactional interface on one record (`TRANSACTIONAL INTERFACE Plot : I[Plot]`)
  is opened to do one transaction. When the user saves and the save is committed, or cancels the
  edits, the transaction is over and the application goes back to the screen the user came from.
  The screen stays open when the save is refused, so that the user can repair the edits, and when
  it was opened directly, with no screen to return to. A transactional interface on the session
  behaves as before.

## v2.16.0 (10 October 2026)

* **An application can run on a database of its own next to the databases of the contexts it
  reaches (DesignChoices OK-27).** An Ampersand script can describe a system of several contexts
  with the statement `CONTEXT A INCLUDES B`; every context then has an application and a database
  of its own. The compiler gives an application a view for every table of another context, and
  the framework fills in the name of that database at installation, from the new setting
  `mysql.contextDatabases` (`AMPERSAND_CONTEXT_DBNAMES`, a list of `<label>=<database name>`
  separated by `;`). A classification that relates concepts of two contexts is restored by the
  application that states it. An application without the setting behaves as before. The runner
  `test/multi-context/run.sh` starts one application per context; its scenarios are a diamond of
  four contexts and the migration case of the RAMiCS 2024 paper on three databases. The bundled
  Ampersand compiler moves from v5.9.9 to v5.10.0, the first release with the statement and with
  the command `ampersand deploy`
  ([Ampersand#1509](https://github.com/AmpersandTarski/Ampersand/issues/1509)).
  The framework's compiler constraint (`>=5.9.2 <6.0.0`) is unchanged.

## v2.15.0 (9 October 2026)

* **The bundled Ampersand compiler moves from v5.9.7 to v5.9.9.** Two things reach a prototype
  with it. The first is speed: a rule whose violations are a difference onto a closure or a
  union, such as both directions of `ENFORCE b := a+`, now compiles to a set difference
  (`EXCEPT`) where it used to compile to a left join onto a temporary table without an index
  ([Ampersand #1708](https://github.com/AmpersandTarski/Ampersand/issues/1708)). On the
  application the change was measured on, the fourteen queries concerned went from 14.6 to 2.6
  seconds together, with the same rows. `EXCEPT` exists from MariaDB 10.3, and the framework
  requires 10.4 or later. The second is that v5.9.8 was the first compiler to generate the
  candidate queries (`deltaQueries` in `conjuncts.json`, `deltaTable` in `relations.json`, the
  delta tables in `database.sql`) and a cost profile per conjunct (`costProfile`). Until now the
  setting `transactions.deltaConjunctMaintenance`, which has been in the framework since
  v2.11.0, had nothing to work with in a published image. Its default stays `off`, so a
  prototype behaves as before; the new fields and tables are additive. The compiler also
  brings `PURPOSE` for `ENFORCE` and `ROLE`, the command `ampersand serve`, every status code
  in the generated OpenAPI description, and violation queries without avoidable Cartesian
  products (see the
  [Ampersand release notes](https://github.com/AmpersandTarski/Ampersand/blob/main/ReleaseNotes.md)).
  The framework's compiler constraint (`>=5.9.2 <6.0.0`) is unchanged.

## v2.14.0 (1 October 2026)

* **A LaTeX text is shown formatted (DesignChoices OK-25).** `app-atomic-markup` has a fifth
  format, `LATEX`: as the flag in `BOX <MARKUP LATEX>`, or per row through the item that
  `formatFrom` names. Formulas appear as mathematics (KaTeX, as MathML that the browser draws
  itself), and headings, emphasis, quotes, lists and theorem-like environments are formatted. A
  command the framework does not know shows its argument, so a text with the author's own
  macros stays readable. On the 28 claim texts of the Artefactenkaart all 516 formulas render.

* **A table can show many rows on a screen (OK-26, a proposal).** `compact` on a `BOX<TABLE>` or
  `BOX<FACETS>` starts the table in the dense stand: every row one line, the table scrolling
  under its own header. Every table header has a button that switches between the roomy and
  the dense stand, and the browser remembers the choice per table until the tab closes. A click on a dense row shows
  its full text. A table without `compact` starts roomy, as before.

## v2.13.0 (30 September 2026)

* **A detail screen shows what a record has (DesignChoices OK-20, a proposal that ships as the
  default).** Every FORM, without a
  change to the model, leaves out a field that is empty and that the user cannot fill. A
  group (a FORM box on `I` inside a FORM) disappears when all of its fields are empty and
  none of them may be filled; groups sit side by side while the width allows. On a
  requirement screen of the Artefactenkaart that listed 27 read-only labels, 18 of them
  without a value, the reader now sees the 9 that say something. `showOnNoRecords` on a
  group shows it while empty, and `showSubOnNoRecords` on a FORM restores every field.

* **A screen on one item carries that item as its title (OK-21).** The heading is the label of
  the item (from its VIEW, else its identifier), with the name of the interface small above
  it.

* **A facet table drops a column that says the same in every row (OK-22).** While at least
  two rows pass and every row has the same value in a column the user cannot edit, that
  column leaves the table and its facet shows the value checked: after choosing a project,
  the column Project no longer repeats it. The panel has one search field instead of a text facet beside it.

* **The screen follows the width of the window (OK-23).** The content uses a wide screen, and
  below 1200 pixels the menu folds into a drawer behind the menu button. The New menu no longer
  lists interfaces that serve programs (API).

## v2.12.0 (30 September 2026)

* **A prototype can show text formatted in its markup language (DesignChoices OK-24).** The
  purpose is that a reader sees the formatting an author wrote, instead of `**bold**` and
  backticks. `BOX <MARKUP MARKDOWN>` on the object that owns a text formats every item of the
  box as Markdown; `GFM` (GitHub-flavoured Markdown), `HTML` and `TEXT` work the same way, and
  `formatFrom="<item>"` takes the format per row from a relation to a format concept. A project
  that wants every text of one concept formatted, in every interface, writes a
  `Concept-<name>.html` that uses the new component `app-atomic-markup`; the documentation now
  describes that route. HTML passes Angular's sanitiser, so a text cannot run code in the
  browser. The frontend gains the dependency `marked`. The regression project `markup` guards
  the formats, the fallback for an unknown format and the sanitising
  (AmpersandTarski/Ampersand#1700, PR #472).

* **The organisation that deploys a prototype can tell its users what the prototype stores.**
  A new reference page, `docs/reference-material/cookies-and-browser-storage.md`, lists the
  one cookie, the two session-storage items, the session record on the server and the IP
  address in the logs, each with its lifetime and purpose, ready for a privacy statement
  (article 13 GDPR). With `frontend.privacyStatementUrl` set, the footer of every screen
  links to that statement. The regression project `privacy-and-cookies` fails when code
  stores something the page does not list (AmpersandTarski/Ampersand#1697).

* **The session cookie no longer depends on the network in front of the application.** It
  is now `SameSite=Lax`, so the browser leaves it out of requests that another site starts,
  which blocks cross-site request forgery. Its `Secure` flag follows the new setting
  `session.cookieSecure` (env `AMPERSAND_SESSION_COOKIE_SECURE`): `auto`, the default, sets
  it when the request arrives over HTTPS, now also behind a reverse proxy that terminates
  TLS and sends `X-Forwarded-Proto: https`; `true` sets it always and is meant for
  production. Before, a prototype behind such a proxy sent its session cookie without
  `Secure`. The PHP session now starts after the settings are loaded
  (AmpersandTarski/Ampersand#1698).

* **A project that stores more than the framework knows how to ask consent.** The guide
  `docs/guides/asking-for-cookie-consent.md` tells when consent is needed, recommends the
  MIT-licensed library CookieConsent v3, and shows the files and Dockerfile lines that add a
  consent banner, a "Cookie settings" button and scripts that wait for consent, without
  changes to the framework (AmpersandTarski/Ampersand#1699).

## v2.11.0 (29 September 2026)

* **The violation cache can be kept up to date from the pairs a transaction touched
  (opt-in, default off; DesignChoices OK-19).** The purpose is a transaction close whose cost
  follows the size of the change instead of the size of the database. The setting
  `transactions.deltaConjunctMaintenance` takes `'off'` (the default: behaviour as in v2.10.0),
  `'shadow'` (both routes run, the full evaluation stays authoritative, and any difference is
  logged as `DELTA SHADOW MISMATCH`) or `'on'`; any other value stops the application at boot
  with a message that names the setting. The delta route needs candidate queries per conjunct
  from the compiler ([Ampersand#1684](https://github.com/AmpersandTarski/Ampersand/issues/1684)).
  No released compiler emits them yet, so for now the setting changes nothing. Measured so far,
  the delta route does not win yet: a close takes 4.2 ms against 3.1 ms on FC5 and 47.0 ms
  against 40.4 ms on RAP, with no difference in outcome over 1 142 replayed FC5 transactions
  (#449).

## v2.10.0 (29 September 2026)

* **A long overview can be narrowed down with facets.** `BOX<FACETS>` is a `BOX<TABLE>`
  with a panel next to it: per column the values the rows carry, each with its number of
  rows, so the reader chooses *open* and *Project X* instead of scrolling through the whole
  list. The kind of facet follows the technical type of the column: a date gets years,
  months and days; a number gets a value list, or a range once it has more than twelve
  values; long text gets a search field; a yes/no property gets two choices. A column that
  holds an object with fields of its own offers those fields as facets as well. The choices
  are kept in the URL, so a filtered view can be bookmarked and sent. See
  `docs/reference-material/built-in-box-templates.md` and DesignChoices OK-15 to OK-17.
  With `facetKind` a modeller chooses the kind of facet where the data does not match
  its type, such as dates kept as text (OK-18).

* **A created row appears once.** After Create in a top-level list, the new row stood twice
  until the page was reloaded: the refresh after the POST already added it,
  and the box added it again (#464).

* **A sort the user chose stays.** In a table with `sortBy`, the sort went back to
  `sortBy` whenever the number of rows changed, after Create, after Delete, and in
  `BOX<FACETS>` after every choice of a facet (#464).

* **A sorted table raises no error in a development build.** A `BOX<TABLE sortable
  sortBy="…">` showed an ExpressionChangedAfterItHasBeenChecked error (NG0100) as soon as
  it opened; production builds were not affected (#464).

## v2.9.0 (10 september 2026)

* **A deployment pipeline can reach the administrative endpoints of an application that
  runs in production mode.** Set `AMPERSAND_SERVICE_KEY` and a request that carries that
  key in the `X-Ampersand-Service-Key` header passes the production-mode gate in front of
  the installer, the population exporter, the reports and the test login. An administrator
  no longer has to choose between a working migration pipeline and an application that is
  protected against an accidental reinstall. Without a configured key nothing changes:
  production mode refuses every such request, as it always did. The key is compared in
  constant time and never appears in a log line, an error message or a response. See
  `docs/guides/configuring-environments.md`.

* **The service key and the database password stay out of the debug log.** `Settings`
  writes every setting it loads to the log at DEBUG level; for these two it now writes
  `'***'` instead of the value.

* **The regression suite is green again on `main`.** `test/projects/project-administration`
  compiles once more (its model used the pre-v4 `rel :: A * B` relation syntax), and
  `test/projects/ifc45` — which cannot install until the compiler lays broad tables out
  differently (#415: the `IfcRoot` table needs 183 `VARCHAR(255)` columns) — declares that
  failure as `known_fail` in its `regression.conf`. The runner reports such a project as
  "known red" instead of FAIL, so `run-regression.sh all` only fails on a new red.

## v2.8.0 (25 August 2026)

* **Sort a table on a column the user does not see.** The new
  `BOX<TABLE sortByAndHide="<column>">` annotation sorts the rows on the named
  (univalent) column and hides that column from the table — for sort keys that are
  bookkeeping, such as a rank or sequence number. It works without `sortable` and
  overrides `sortBy`; `order` sets the direction. See
  `docs/reference-material/built-in-box-templates.md`.

* **Skip the close's re-evaluation of rule queries the ExecEngine has just evaluated**
  (opt-in). With `transactions.skipCleanConjuncts: true` the transaction close keeps the
  in-memory result of a conjunct that was evaluated in this transaction with no mutation
  registered afterwards — typically by the ExecEngine's last fixpoint iteration — instead
  of running the same violation query a second time. Sound because a violation query is a
  deterministic function of the database state and no other writer can intervene within
  one SQL transaction on one connection. Default `false` (#443).

## v2.7.0 (15 August 2026)

* **Measure where a prototype spends its time, with OpenTelemetry.** Tracing is off by
  default and switches on through environment variables — no code changes to a generated
  prototype. Each request gets a root span with phase spans for application init, session
  init, every conjunct evaluation, the ExecEngine run and the transaction close;
  zero-code instrumentation covers database, HTTP and I/O calls. A Jaeger overlay
  (`compose.otel.yaml`) shows the traces; the guide is
  `docs/guides/measuring-performance-with-opentelemetry.md`. Completes the OpenTelemetry
  line started by Peter Zandbergen (#235, #243).

* **SESSION/ONE-scope interfaces no longer produce dead links.** The "New" menu and the
  `BOX<FORM>` create buttons skip these singleton concepts, the interface dropdown links to
  their base path, and a bookmarked `/{session-route}/{id}` URL redirects to the base path
  instead of a 404 (#431, #433, #434 by Sebastiaan Joosten).

* **Error toasts show the backend's message again.** The interface error handlers read a
  response field that did not exist, so their toasts showed an empty detail. They now show
  the backend's message, and in debug mode the stack trace.

* **Import-bootstrap mode: load a large dataset before the invariants take over.** A prototype
  configured with `global.importMode` (or env `AMPERSAND_IMPORT_MODE=true`) boots locked into
  the import screen: the server answers 423 on everything else and the frontend hides the
  navigation. Imports commit with deferred invariant checking, so data loads across many files
  through inconsistent intermediate states. A "Start checking" button runs the one-time full
  invariant check — green unlocks the application permanently, red keeps it locked and shows
  the violations. A (re)install locks it again. See DesignChoices OK-09.

## v2.6.0 (14 August 2026)

* **A model compiled with Ampersand v5.9.4 or later now boots.** Since compiler
  v5.9.4 a concept gets a SQL table only when it stores relations or some
  generated query enumerates it; other concepts arrive with `conceptTable: null`.
  The framework only accepted that for `ONE` and refused to load the model for
  every other concept. A concept without a table now behaves like `ONE`: model
  load accepts it, the atom-level operations skip the table writes, and its
  population reads as empty — which is exact, because by the compiler's own
  criterion no generated query reads such a concept's population.

* **The bundled Ampersand compiler moves to v5.9.7.** This compiler carries the new
  `ampersand incremental-bench` command and the releases up to v5.9.7 (see the
  [Ampersand release notes](https://github.com/AmpersandTarski/Ampersand/blob/main/ReleaseNotes.md)).
  The framework's compiler constraint (`>=5.9.2 <6.0.0`) is unchanged, so prototypes built
  with any compiler from v5.9.2 onwards keep working.

* **Bulk-load mode: a population import of n records now runs in O(n) instead of O(n²).**
  Importing record-by-record used to re-evaluate the affected invariants with a
  full-population query on every record, so record k paid a pass over ~k rows. A resource
  `POST` with `?defer=true` commits each record without evaluating conjuncts; the caller
  runs one validation pass afterwards (`GET /admin/ruleengine/evaluate/all`). A dry run
  never defers, because its purpose is to check invariants. During a bulk load, data is
  committed durably before the final validation, so a failing invariant is reported rather
  than rolled back (see DesignChoices OK-07). Measured on a 400-chunk import: baseline
  per-chunk time rises 15s→30s, defer mode stays flat.

* **Population import now reads YAML as well as JSON, and recognizes the format from the
  file content.** Uploading a population no longer depends on the file extension: the
  importer inspects the content, so a JSON or YAML population imports whether it is named
  `.json`, `.yaml`, `.txt` or has no extension at all. YAML is offered as a human-friendlier
  authoring format (comments, no mandatory quotes and commas). It is transcoded to JSON and
  imported by the very same importer as JSON, so the two formats behave identically — neither
  accepts what the other rejects. Excel (`.xls`/`.xlsx`/`.ods`) import is unchanged. Tests:
  `test/projects/import/`. Resolves AmpersandTarski/ampersand#1673.

* **Uploading a file that is not a population now reports a clear error instead of a false
  success.** A JSON or YAML document without an `atoms` or `links` key (e.g. an unrelated YAML
  file) used to "import successfully" while changing nothing. It is now rejected with
  `Invalid population file: expected an 'atoms' and/or 'links' key`, matching how the Ampersand
  compiler rejects such a file at compile time. A well-formed but empty population
  (`{"atoms":[],"links":[]}`) still imports.

## v2.5.2 (16 July 2026)

* **Search results now respect the session's read rights.** `GET /api/v1/search`
  returned every matching atom together with the stored value that matched, without
  checking whether the session may read it. A session holding no role at all (not
  logged in) received those values. A concept is now only searched when the session
  has at least one interface to open it in — the criterion the module already applied
  when presenting the interfaces per result. Prototypes that keep data behind
  role-restricted interfaces are advised to upgrade to this release. Tests:
  `test/search-guard/`.

* **`I[SESSION]` now only contains live sessions.** Expired session atoms used to
  accumulate until an admin manually called `/admin/sessions/delete/expired`. The
  framework now garbage collects them whenever a new session starts, so at any
  moment `I[SESSION]` holds only sessions that were active within
  `session.expirationTime`. Safe under concurrent requests (advisory lock,
  idempotent atom delete, per-atom commits); the admin endpoint remains available
  for manual cleanup. Concurrency tests: `test/session-gc/`.

## v2.5.1 (15 July 2026)

* **A login no longer silently degrades to an anonymous session.** At app startup
  several API requests left in parallel before the browser held a session cookie;
  the backend answered each with its own fresh session, and whichever response
  arrived last won the browser's cookie jar. A straggler arriving after login
  (e.g. delayed behind a long login commit) replaced the logged-in session with an
  anonymous one, after which every request returned 401. The frontend now
  serializes the very first backend request, so the session cookie is established
  before any other request goes out (`SessionBootstrapInterceptor`).
* **Variable fonts load again (no 500 on `*.var.*.woff2`).** Apache's mime module
  treats ".var" anywhere in a filename as a type map, breaking the Inter variable
  font that ships with the theme since v2.5.0. Both the production image
  (`apache-conf/.htaccess`) and the dev image (`docker/apache/000-default.conf`)
  now remove that handler, so downstream projects can drop their own workaround.
* **Sortable tables sort again, without red error toasts.** Every render of a
  `BOX<TABLE sortable>` raised "can't access property tableService, this.dt is
  undefined" and clicking a column header could not sort: the header cells live in
  a template outside the p-table, where PrimeNG's sort directives cannot reach the
  table. The framework now ships its own sort directives that can
  (`appSortableColumn`/`app-sort-icon`; regression vehicle: `test/projects/box-annotations`,
  interface "Categories (sortable)").
* **An empty field no longer crashes PROPBUTTON and RAW boxes.** A UNI expression
  without a value arrives as `null`; the page raised "can't access property label,
  t is null" and stopped rendering the rest of the form. Such fields now simply
  render nothing (regression vehicle: `test/projects/propbutton-unit-test`).

## v2.5.0 (14 July 2026)

* **Ships with Ampersand compiler v5.9.3.** This compiler release changes only its
  own build and test infrastructure; generated prototypes are identical to v5.9.2.
  The compatibility constraint stays `>=5.9.2`.
* **The navigation menu scales beyond a handful of interfaces** (issue
  [#406](https://github.com/AmpersandTarski/prototype/issues/406)). Menu structure is
  presentation, not semantics, so the framework offers structure without any change
  to the model:
  * With the new setting `frontend.menuGrouping: byType`, the installer groups list
    interfaces (expression ⊆ `V[SESSION*Concept]`) into one submenu (label via
    `frontend.menuGroupingLabel`, default "Lists"); task screens (expression ⊆
    `I[SESSION]`) stay top-level. Default `none` keeps the flat menu.
  * The new setting `frontend.menuMode: horizontal` renders the menu as a horizontal
    bar with dropdown submenus; items that do not fit move into a "More" dropdown, so
    every item stays reachable at any viewport width. Below the desktop breakpoint the
    bar falls back to the existing mobile drawer.
  * Reinstalling the navigation menu now first clears the old population: reinstalls
    are idempotent and leave no stale items (manual menu edits are therefore
    re-applied from the default on reinstall — override via population instead).
  * The frontend menu builder attaches submenu containers to their parent (they used
    to render as stray root sections), searches parents recursively and orders items
    by `seqNr`.

## v2.4.8 (13 July 2026)

* **A TRANSACTIONAL interface pulled in as a subinterface reference now brings its
  SAVE/CANCEL bar along.** The compiler inlines a referenced interface
  (`"label" : <expr> INTERFACE <name>`) into the referring interface's template, so
  the referenced interface's component never instantiated and its bar, border and
  buffering were lost — the login fields of a wrapped `TRANSACTIONAL INTERFACE
  Aanmelden` rendered inline and committed directly. The framework now detects such
  references via `interfaces.json` (`refSubInterfaceName` + `isTransactional`): the
  inlined subtree gets its accent border and SAVE/CANCEL bar, and edits inside it are
  buffered until SAVE (or a PROPBUTTON click) commits them as one transaction. Edits
  outside the subtree stay direct. (Frontend-only; compiler stays v5.9.2.)

## v2.4.7 (13 July 2026)

* **The transaction bar no longer shows the resource label.** The bar in the accent
  border of a transactional interface read "Editing 1[SESSION]" (the raw
  `id[Concept]` fallback of the interface's root resource), which leaked a
  technical identifier into the UI. It now reads just "Editing" (clean) or
  "Unsaved changes" (dirty). (Frontend-only; compiler stays v5.9.2.)

## v2.4.6 (12 July 2026)

* **No more spurious "You do not have access to this page" toast on editable text
  fields.** Every editable `ALPHANUMERIC` field asked the backend to list its concept
  (`GET resource/<concept>`) for autocomplete/validation, but scalar concepts are
  deliberately not listable, so the request always returned 403 and popped an
  access-denied toast on each such field. The atom editor no longer issues that doomed
  request; input is validated by the backend as before. (Frontend-only; compiler stays
  v5.9.2.)

## v2.4.5 (12 July 2026)

* **The SAVE/CANCEL controls of a transactional interface now live in the accent
  border of the (sub-)interface the transaction applies to**, as a footer inside the
  blue box, instead of a global bar at the bottom of the window. **CANCEL is shown
  only while there are buffered edits to roll back**; when the interface just shows
  committed database content there is nothing to cancel, so the button is hidden.
  SAVE stays visible (disabled while an invariant is violated).
* **Bundled Ampersand compiler upgraded to v5.9.2.** This fixes two compiler issues
  in the "Any"-role model: (1) a normaliser bug that made `sessionAllowedRoles` the
  full `SESSION*Role` cartesian, so a login-enabled prototype granted every session
  every role — now a session only gets its IAM roles plus Anonymous; (2) role-less
  interfaces (coupled to the `"Any"` wildcard) now also appear in the navigation
  menu for authenticated sessions, not only reachable by URL. The supported range in
  `backend/generics/compiler-version.txt` moves to `>=5.9.2 <6.0.0`; the image
  reference is bumped in `Dockerfile`, `dev.Dockerfile`, the frontend-tests workflow
  and the docs.

## v2.4.4 (9 July 2026)

* **An interface without a `FOR`-clause is reachable again under the new "Any"-role
  access model.** Ampersand v5.9.1 delivers a role-less interface coupled to the single
  role `"Any"` (instead of expanding it to every role). Access is granted per active
  role, so such an interface would otherwise match no concrete session role and return
  403 for everyone. The runtime now treats `"Any"` as a wildcard: any **authenticated**
  active role reaches the role-less interfaces, but the **Anonymous** (no-user) role does
  not — a userless session still only reaches interfaces explicitly `FOR Anonymous` (e.g.
  the login/landing page). `"Any"` is never a role a session can hold or activate: it is
  excluded from the login-disabled role set and hidden from the role picker.
* **Bundled Ampersand compiler upgraded to v5.9.1**, the first compiler that emits the
  "Any"-role contract (the `"Any"` role atom and role-less interfaces coupled to `"Any"`).
  The supported range in `backend/generics/compiler-version.txt` moves to `>=5.9.1
  <6.0.0`; the image reference is bumped in `Dockerfile`, `dev.Dockerfile`, the
  frontend-tests workflow and the docs.

## v2.4.3 (8 July 2026)

* **Transactional interfaces are now model-driven and opt-in.** An interface is
  transactional only when the model declares `TRANSACTIONAL INTERFACE` (the compiler
  records this as `isTransactional` in `interfaces.json`); a plain `INTERFACE` is
  **Direct** (immediate commit). Previously every interface buffered edits by default;
  that Transactional default is removed — an absent/false `isTransactional` means no
  transactional functionality. A transactional interface is marked with an accent
  border, shows its **SAVE**/**CANCEL** controls from the moment it opens, and — when
  SAVE is disabled by a violated invariant — lists the concrete violation messages on
  hover. Reference: `docs/reference-material/transactional-interfaces.md`.
* **Bundled Ampersand compiler upgraded to v5.9.0**, the first compiler that parses
  `TRANSACTIONAL INTERFACE` and emits the `isTransactional` flag on every interface —
  which the transactional feature above depends on. The supported range in
  `backend/generics/compiler-version.txt` moves to `>=5.9.0 <6.0.0`, and the image
  reference is bumped in `Dockerfile`, `dev.Dockerfile`, the frontend-tests workflow
  and the docs.

## v2.4.2 (8 July 2026)

* CI: the release workflow (`.github/workflows/release.yml`) moves from the soon-to-be-retired `ubuntu-22.04` runner to `ubuntu-24.04` (current LTS). The Ubuntu 22.04 runner images begin deprecation on 17 Sep 2026 and are unsupported from 17 Apr 2027, after which the build environment stops receiving security patches. No framework code changes; the runner builds the image but is not part of it, so this does not by itself change the shipped image's dependencies or its `php:8.3-apache-bookworm` base — those remain the actual vulnerability surface (kept current via Dependabot and by rebuilding the base image on each release).

## v2.4.1 (7 July 2026)

* Bundled Ampersand compiler upgraded to **v5.8.0**. It adds the transitive-reduction operator `%` (for an acyclic endorelation `r`, `r%` is the Hasse diagram, syntactic sugar for `r - (r;r+)`), replaces four unsound Kleene normalizer laws with sound unfoldings, and fixes two SQL-generation bugs around `r*` (the zero-step identity pairs were missing, and a `*/` inside a term could terminate a generated SQL comment early). No framework code changes; the supported compiler range in `backend/generics/compiler-version.txt` (`>=5.6.2 <6.0.0`) still holds. The image reference is bumped in `Dockerfile`, `dev.Dockerfile`, the frontend-tests workflow and the docs.

## v2.4.0 (7 July 2026)

* New feature: **per-interface transaction mode** — an interface runs as `Transactional` or `Direct`. Reference: `docs/reference-material/transactional-interfaces.md`.
  - **Transactional** (the new default): the interface buffers the user's edits on the client; nothing commits until the user presses **SAVE**. **CANCEL**, or navigating away ("Lose your edits?"), discards the buffer. SAVE is enabled only when the buffered edits leave no invariant rule violated.
  - **Direct**: every edit commits immediately, as before.
  - **Behaviour change**: because the default is `Transactional`, an interface that previously committed each edit on blur now waits for SAVE. A **PROPBUTTON** flushes the buffer on click (it acts as the SAVE), so single-click forms — including login — keep working unchanged. Set an interface to `Direct` via `TransactionModeService` to restore the old per-edit commit.
  - Frontend: buffer + `save`/`cancel`/`commitAction` + dry-run validation in `frontend/src/app/shared/interfacing/ampersand-interface.class.ts`; `TransactionModeService` and `TransactionService` in `frontend/src/app/shared/services/`; global SAVE/CANCEL bar in `frontend/src/app/layout/transaction-bar/`; `unsavedChangesGuard` (`frontend/src/app/shared/guards/`) attached to every generated route via the `project.module.ts.txt` route template; PROPBUTTON flush in `box-prop-button.component.ts`.
  - Backend: a `?dryRun=` query parameter on the resource PATCH endpoint (`backend/src/Ampersand/Controller/ResourceController.php`) validates a buffered edit set without committing, on the existing `Transaction::dryRun()`. Default `false`, so the endpoint stays backwards compatible.
  - The mode is runtime-changeable (`setOverride`, `setDefault`); a future compiler version will declare it per interface via the box header.
  - Current scope: buffering covers field/link edits (`patch`); creating or deleting a whole atom (`POST`/`DELETE`) still commits immediately.

* Fix: **read-only multi-line text keeps its line breaks**. The `BIGALPHANUMERIC` and `HUGEALPHANUMERIC` atomic components rendered a read-only value with HTML interpolation, which collapses newlines, so a multi-line value (e.g. a compiler message) ran together on one line. Both now render with `white-space: pre-wrap`.

* New feature: **Monaco code editor with clickable diagnostics**.
  - An editable `HUGEALPHANUMERIC` now renders as a [Monaco](https://microsoft.github.io/monaco-editor/) code editor (line numbers, etc.) instead of a plain textarea. Monaco is loaded on demand from `assets/monaco` (copied by the build), so it stays out of the main bundle until an editor is shown. New `MonacoEditorComponent` + loader in `frontend/src/app/shared/monaco-editor/`.
  - A read-only `BIGALPHANUMERIC` (e.g. a compiler message) renders every `file:line[:column]` position as a clickable link that moves the code editor's cursor there, via a new `EditorService` and `DiagnosticsTextComponent`.
  - Monaco reports a blur asynchronously, so the editable `HUGEALPHANUMERIC` commits its value shortly after typing stops (debounced) as well as on blur, so the value is persisted before a following action (e.g. a Compile button) flushes the transaction.

* Fix: **a dry run no longer runs the ExecEngine**. A transactional interface validates a buffered edit set with a `?dryRun=` PATCH. That request now only evaluates the invariant rules; it no longer calls `runExecEngine()` (nor `checkProcessRules`), so a dry run cannot trigger a side-effecting ExecEngine function (e.g. one that shells out to a compiler) on an edit set the user has not committed.

* New feature: **a PROPBUTTON is disabled while a code editor on the page is empty**. When a Monaco editor is mounted and empty, its `EditorService` reports that, and PROPBUTTONs (e.g. a Compile button) disable themselves — an action on an empty editor makes no sense.

* Fix: **a 401 returns the user to the start page**. When loading an interface's data fails with `401` (the session is gone), the app navigates to `/` instead of leaving the user on a page that can only show loading skeletons. Field-level fetches that legitimately `401` (such as the anonymous login form's) do not trigger it, and the `/` and `/login` routes are exempt, so the login page keeps working. Reconciled with the v2.3.0 error-handling refactor: the redirect is now a status side-effect in `HttpErrorInterceptor` (no `switch`/`sendErrorMessage`); all other errors re-throw to `GlobalErrorHandler` as before.

## v2.3.1 (6 July 2026)

* New feature: **streaming JSON population import**. `POST /api/v1/admin/import` of a `.json` population file no longer loads the whole file into memory three times (raw string, decoded tree, `Atom`/`Link` object arrays); a new `Ampersand\IO\JsonPopulationImporter` reads the file incrementally (dependency `halaxa/json-machine`) and calls `Atom::add()`/`Link::add()` per item. Peak memory is now bounded by the largest single block (one concept's atom list or one relation's link list), not by the total population size — a 60 MB file with 2 M atoms imports at ~10 MB peak. The file format, the REST API and the response are unchanged, and the import still runs inside one transaction, so the all-or-nothing guarantee (invariants checked at commit, full rollback otherwise) is identical. Works for any Ampersand script and population. This removes the memory ceiling on importing large real-world models; it does not change import duration (still one `add()` per item). `Population::loadFromPopulationFile()` remains for the in-memory use cases (installer, export round-trips).

* Bugfix: **an edit field no longer loses the text the user is typing when a concurrent server sync lands.** After every mutation the interface re-syncs (`syncWithServer`, interim fix for [#298](https://github.com/AmpersandTarski/prototype/issues/298)) and `mergeDeep`s the fresh server data into the in-memory resource. That merge overwrote scalar values **unconditionally** — including the value in a field the user was at that moment typing into (most visible when a slow exec-engine cascade made the sync land seconds later, in a sibling field).
  - Fix: a small focus registry (`frontend/src/app/shared/helper/edit-registry.ts`). Atomic inputs mark themselves on `(focus)` and clear on `(blur)`; `mergeDeep` takes an optional `isProtected` predicate (`frontend/src/app/shared/helper/deepmerge.ts`) and skips a field that is currently focused. `syncWithServer` (`frontend/src/app/shared/interfacing/ampersand-interface.class.ts`) passes that predicate. Focus-based on purpose: a field's OWN post-patch sync (fired on blur, focus already gone) must still update it. Wired for text inputs in `atomic-alphanumeric`; other atomic components can adopt the same `markEditing()`/`clearEditing()` hooks on `BaseAtomicComponent`.

## v2.3.0 (6 July 2026)

* Bugfix: **real HTTP errors are now surfaced instead of the cryptic `EmptyError: no elements in sequence` toast.** When a backend request failed (session expired `401`, missing resource `404`, backend `500`, gateway timeout `504`, …), the user saw a red "EmptyError / no elements in sequence" toast that hid the actual cause.
  - Root cause: `HttpErrorInterceptor` caught the error and returned an empty `of()`. Every generated top-level interface component (and `InterfacesJsonService`) reads its data with `firstValueFrom(...)`, which throws `EmptyError` on a stream that completes without a value; `GlobalErrorHandler` then displayed that secondary error.
  - Fix: `frontend/src/app/backend/http-interceptors/http-error-interceptor.ts` now re-throws the original `HttpErrorResponse` (keeping the `404 → /404` navigation as a side-effect), so consumers reject with the real error. `frontend/src/app/core/global-error-handler.ts` is the single toast presenter and prefers the backend message (`error.error.msg`) over Angular's verbose auto-generated string. `InterfacesJsonService` is fixed by the same change, because its own `catchError` now fires.
* Tests: added FILTEREDDROPDOWN end-to-end regression specs covering the Default tab and all four tabs.

## v2.2.0 (6 July 2026)

* New feature: **restored BOX-template annotations** that were lost in the AngularJS → Angular migration (framework v1.18.0). The Ampersand compiler already forwards every BOX-header key/value to the template generically (`renderTemplate` in `ProtoUtil.hs`), so these are frontend-only and need no compiler change. Implemented in `frontend/src/app/generated/.templates/Box-*.html` and `frontend/src/app/shared/box-components/`:
  - **TABLE**: `noHeader` ([#300](https://github.com/AmpersandTarski/prototype/issues/300)), `hideOnNoRecords` ([#301](https://github.com/AmpersandTarski/prototype/issues/301)), `title` ([#302](https://github.com/AmpersandTarski/prototype/issues/302)), `showNavMenu` ([#304](https://github.com/AmpersandTarski/prototype/issues/304)).
  - **FORM**: `hideOnNoRecords` ([#305](https://github.com/AmpersandTarski/prototype/issues/305)), `hideSubOnNoRecords` ([#306](https://github.com/AmpersandTarski/prototype/issues/306)), `hideLabels` ([#307](https://github.com/AmpersandTarski/prototype/issues/307)), `title` ([#308](https://github.com/AmpersandTarski/prototype/issues/308)), `showNavMenu` ([#310](https://github.com/AmpersandTarski/prototype/issues/310)).
  - **TABS**: `title` ([#311](https://github.com/AmpersandTarski/prototype/issues/311)), `hideOnNoRecords` ([#313](https://github.com/AmpersandTarski/prototype/issues/313)), `hideSubOnNoRecords` ([#314](https://github.com/AmpersandTarski/prototype/issues/314)). `hideSubOnNoRecords` filters the rendered tab panels per record (`BoxTabsComponent.visibleTabs`) instead of using `*ngIf` on `<p-tabPanel>`, avoiding the PrimeNG tab-index problem.
  - **RAW**: `table` ([#316](https://github.com/AmpersandTarski/prototype/issues/316)), `form` ([#315](https://github.com/AmpersandTarski/prototype/issues/315), wrapped as a non-submitting `<form>`).
  - `showNavMenu` reuses the existing `app-ifcs-dropdown` and the `_ifcs_` data that `Options::DEFAULT_OPTIONS` already includes in every interface read.
  - New test project `test/projects/box-annotations` exercises every annotation.
  - Docs: `docs/reference-material/built-in-box-templates.md` (user reference), `docs/reference-material/box-template-architecture.md` (the generic annotation mechanism) and `docs/guides/box-template-development-guide.md` (how to add an annotation).
  - **Not included**: `noRootTitle` ([#303](https://github.com/AmpersandTarski/prototype/issues/303)/[#309](https://github.com/AmpersandTarski/prototype/issues/309)/[#312](https://github.com/AmpersandTarski/prototype/issues/312)). It must suppress the interface heading in `component.html`, which is rendered without the box header's key/values, so it needs a compiler change rather than a framework edit.

## v2.1.5 (2 July 2026)

* Bundled Ampersand compiler upgraded to **v5.7.0**. This is the first released compiler that generates `generics/openapi.json` (an OpenAPI 3.0 description of the prototype's REST API) and supports `--[no-]production` / `--[no-]openapi`, which **activates the OpenAPI publication feature shipped in v2.1.1**: a development build now serves the spec at `GET /api/v1/openapi.json` and a Swagger UI at `GET /api/v1/docs`; a production build (compiler `--production`) generates no spec and sets `global.productionEnv = true`, so nothing is published. No framework code changes.

## v2.1.4 (1 July 2026)

* Bundled Ampersand compiler upgraded to **v5.6.3**. From v5.6.2 the compiler makes `PrototypeContext.sessionActiveRoles` univalent (`[UNI]`), so a session activates at most one role — the backend counterpart of the single-active-role role switcher shipped in v2.1.3. It also brings convergent NavMenu role maintenance (removes an oscillation warning from every generated prototype) and a new IFC/EXPRESS/STEP reader. The minimum supported compiler version is raised to `>=5.6.2` accordingly.

## v2.1.3 (30 June 2026)

* New feature: **single active role** — the role switcher in the top bar now activates exactly one role at a time. Picking a role activates it and deactivates every other role, so a session always has a single active role (a single-choice list, not independently toggled roles). The picker hides itself when there is nothing to choose (at most one selectable role besides `Anonymous`); after switching it rebuilds the side menu and returns to the start page when the current page is not visible to the new role.
  - Frontend only: `frontend/src/app/admin/roles/roles.service.ts` (`activateRole` replaces the toggling `patchRole`) plus `roles.component.ts` / `roles.component.html`.
  - Pairs with Ampersand ≥ v5.6.2, which declares `PrototypeContext.sessionActiveRoles` as `[UNI]` (a session has at most one active role). The existing backend `setActiveRoles` / `toggleActiveRole` already apply the per-role active flags the switcher sends, so no backend change is needed.

## v2.1.1 (22 June 2026)

* Bugfix import: **OBJECT atom identities longer than 254 characters are now deterministically shortened** to `<first 243 chars>_<10 hex chars of sha1(id)>` in `Atom::setId` (OBJECT case), so they stay unique within the `VARCHAR(255)` identity column. This covers both runtime importers (Excel + JSON population) and the API, because every atom is built via `new Atom`. The algorithm is byte-for-byte identical to the Ampersand compiler's `shortenObjectId` (Ampersand ≥ v5.6.1), so a compile-time-imported object atom and the same atom created at runtime map to the same database row. Shared known-answer vector: `"a" × 300 → "a" × 243 + "_003ef1ba9e"`.

* Compiler upgrade: the Ampersand compiler image is bumped from `ampersand-compiler:20260617` (v5.5.6) to `ampersand:v5.6.1` in `Dockerfile` and `dev.Dockerfile`. v5.6.1 is required by `backend/generics/compiler-version.txt` (`>=5.6.1`) and provides the matching `shortenObjectId` for the object-identity bugfix above.

* New feature: **full-text search module** — a home-screen search box searches across all stored data of the prototype and lets the user open each found atom in any interface that can display it.
  - New `SearchController` (`backend/src/Ampersand/Controller/SearchController.php`) and route file `backend/bootstrap/api/search.php` (`GET /api/v1/search?q=<term>`, auto-loaded via the existing `api/*.php` glob).
  - **TType-aware**: it searches every stored column whose TType the term could be a value of (e.g. `983` in `INTEGER` *and* alphanumeric columns; `Solanum` only in alphanumeric columns). `OBJECT`, `PASSWORD`, `BINARY*`, `BOOLEAN` and `TYPEOFONE` columns are never searched. This is invisible to the user.
  - Results are the **entity atoms** that own a matching value; each is returned in the `ObjectBase` shape (`_id_`, `_label_`, `_ifcs_`) with the interfaces that can display it (via `AmpersandApp::getInterfacesToReadConcept`).
  - New frontend feature `frontend/src/app/search/` (standalone `SearchComponent`, `SearchService`), wired into the home screen via `app.layout.module.ts` and `home.component.html`. Reuses the application's interface route map for navigation.
  - Design notes: `docs/reference-material/search-module.md`.

* New feature: **OpenAPI publication** — the compiler-generated `openapi.json` is now served by the running prototype, with a Swagger UI.
  - `GET /api/v1/openapi.json` returns the spec; `GET /api/v1/docs` renders a Swagger UI (loaded from CDN). Both routes are public (no session/checksum middleware) so external tooling (Postman, codegen) can read them, with `Access-Control-Allow-Origin: *` on the spec.
  - New `OpenApiController` (`backend/src/Ampersand/Controller/OpenApiController.php`) and route file `backend/bootstrap/api/openapi.php` (auto-loaded via the existing `api/*.php` glob).
  - **Production vs development is driven by the compiler**: a development build generates `openapi.json` and sets `global.productionEnv = false`; a production build (compiler `--production`) does neither. The controller publishes the spec only when not in production **and** the file exists, so compiler and framework behave consistently. The compiler flag `--[no-]openapi` overrides whether the file is generated.
  - Requires a compiler that emits `global.productionEnv` and supports `--production` (Ampersand ≥ the build that adds these). With older compilers `productionEnv` defaults to `false` (development) and the spec is published when present.

* Compiler upgrade: the Ampersand compiler image is bumped from `20260322` to `20260617` in `Dockerfile` and `dev.Dockerfile`. The documented tag in `docs/guides/updating-and-releasing.md` and `docs/reference-material/prototype-framework.md` is updated to match. This compiler generates `openapi.json` and supports `--[no-]production` / `--[no-]openapi` (see the OpenAPI publication entry above).

* New feature: **multi-value (multi-column) spreadsheet import** — the runtime importer now handles multi-value cells the same way as the Ampersand compiler's compile-time importer.
  - A header cell `[Concept,]` (a concept name plus a delimiter, wrapped in square brackets) lets a single spreadsheet cell hold multiple atoms separated by that delimiter. Each value is trimmed and empty values are dropped.
  - RELATION approach: target multi-value, source multi-value (cartesian product), and flipped (`~`) relations. INTERFACE approach: multi-value sub-interface columns.
  - Block detection now matches the compiler's `isStartOfTable`: a bracketed cell in column A only starts a new block when the cell directly above is not bracketed, so a source `[Concept,]` on the concept row is not mistaken for the start of a new block.
  - Tests (standalone, on-demand — not wired into CI): `test/unit/ExcelImporterMultiValueTest.php` and `test/projects/import-multivalue/`.
* Bugfix signal notifications: individual violation messages were never shown to the user — only the rule-level message was displayed.
  - Root cause: in `logging-interceptor.ts`, the `violationMessages` string was built by iterating over `signal.violations[]` but then **discarded**; `sendMessage()` was called with only `field.message` and no `detail`.
  - Fix: violation messages are now concatenated and passed as the `detail` parameter, analogous to how invariant violations are already displayed.
  - Signal notifications are additionally made **sticky** (no auto-close, `sticky: true`). Because a signal demands user action, it must remain visible until the user explicitly dismisses it with the × button.
* New feature: **admin mode / production environment** — developer and model-debugging interfaces are hidden by default.
  - Background: interfaces from `PrototypeContext.*` (Installer, population management, rule/relation inspectors, etc.) were always shown in the navigation menu, also in deployments meant for end users.
  - A new backend setting `global.productionEnv` is exposed to the frontend via the navbar response (`SessionController`). When set, `AngularJSApp::getNavMenuItems()` filters out every interface whose name starts with `PrototypeContext.`.
  - The frontend adds an **"Admin" toggle** (`p-inputSwitch`) in the topbar. `MenuService` keeps the admin-mode state in a `BehaviorSubject`, persisted in `sessionStorage`, and exposes `getNavbar()`.
  - `app.menu.component` rebuilds the menu from the navbar: developer interfaces (`PrototypeContext.*`) and the admin menu items are only shown when admin mode is active **and** the app is not in production. In production the toggle has no effect.
  - `Navbar` type (`navbar.interface.ts`) gains an optional `productionEnv` field.

* Code style: project-wide **Prettier reformatting** of the frontend (line wrapping, trailing commas, `var` → `const`, import wrapping). No behavioural changes. Added `eslint-plugin-storybook` dev dependency.

* New feature: **dedicated signals page** — violations of MAINTAIN rules are no longer shown as transient toast notifications.
  - Background: signal (process rule) violations were previously shown as blue toast messages in the corner of the screen. Individual violations were discarded; only the rule-level message was shown. Violations could not be inspected further.
  - The new approach replaces toast messages with a **dedicated page at `/signals`**:
    - All current signal violations are shown, grouped per rule (accordion), with the individual violation messages and clickable interface links per violation.
    - Data is read directly from the conjunct violation cache (`__conj_violation_cache__` database table) via a new backend endpoint `GET /admin/signals`. This endpoint filters violations to the currently active roles (same as `checkProcessRules()`).
    - The page has a "Ververs" button to refresh the data manually.
  - A **badge icon** (⚠ with count) appears in the topbar whenever there are open signal violations. Clicking it navigates to `/signals`.
  - `Signal` type in `notifications.interface.ts` is now exported so it can be used by other parts of the frontend.
  - New `SignalService` (`signal.service.ts`) maintains the current signal state as a reactive `BehaviorSubject<Signal[]>`, updated by the interceptor and the signals page.
  - `LoggingInterceptor`: instead of calling `sendSignalMessage()` for each signal, signals are now routed to `SignalService.update()`.
  - New backend: `GET /admin/signals` in `RuleEngineController::getSignalViolations()`. No extra role requirement — only violations relevant to the active roles are returned.

* `atomic-object`: `editAsText` input is now **deprecated** and has no effect.
  - The component always renders a `p-dropdown` with `[editable]="true"` for UNI updatable relations. This dropdown already supports typing-to-filter (same as the old text input), so no functionality is lost.
  - Eliminates the need for per-concept `Concept-X.html` template files that existed only to suppress `editAsText`.
  - The `editAsText` input remains accepted for backwards compatibility but is ignored.
  - `#uniUpdateText` template removed from `atomic-object.component.html`; dead code (`editTextValue`, `uniTextValue()`, `onEditTextChange()`, `finishTextEdit()`) removed from `atomic-object.component.ts`.

## v2.1.0 (13 May 2026)

* Bugfix `atomic-object`: in `cRud` mode with a non-UNI relation, existing atoms were never displayed — the column appeared empty even when backend data was present.
  - Root cause: the `#nonUni` template renders via `*ngFor="let object of selection()"`, but the `selection` signal was only initialised inside the reactive chain that is skipped for read-only mode (`canUpdate() = false`). So `selection` always stayed `[]`.
  - Fix: immediately before the early return, `selection.set([...this.data])` is called when `!isUni`. The UNI read-only path (`#uniRead`) reads `resource[propertyName]` directly and was unaffected.

* Bugfix `atomic-alphanumeric`: typing a new value in a standalone `setRelation` field (e.g. `projectMaster cRUd`) was immediately reverted after pressing Enter.
  - Root cause: when the autocomplete options endpoint (e.g. `resource/Employee`) returns HTTP 403, `options` was set to `[]` and the client-side validation guard `!options.includes(val)` rejected every typed value.
  - Fix: `options` is now typed `string[] | null`; `null` means "fetch failed / not loaded". Client-side validation is only applied when `options !== null` (i.e. a successful fetch returned a non-empty list). If `null`, the backend validates.
  - `*ngFor` in the datalist templates updated to `(options ?? [])` to avoid errors when `options` is `null`.

* Bugfix `AmpersandInterfaceComponent.delete()` / `BaseAtomicComponent.delete()`: clicking the trash icon deleted the atom in the backend but the UI kept showing the old value until a manual page refresh.
  - Fix: after the HTTP DELETE, `AmpersandInterfaceComponent.delete()` now does a GET to the root interface path and applies `mergeDeep` with the fresh backend data — identical to how `patch()` handles response content. This means: commit + invariants hold → atom disappears immediately; rollback due to invariant violation → atom stays visible (invariant checking remains fully intact).
  - `BaseAtomicComponent.delete()` simplified to a bare `.subscribe()` since the data refresh and `patched.emit()` are now handled upstream in `AmpersandInterfaceComponent.delete()`.

* Bugfix `BOX<FILTEREDDROPDOWN>`: did not work for scalar concept types (ALPHANUMERIC, Integer, Date) — the backend returns a plain string instead of a `{_id_, _label_}` object, so the dropdown could neither display nor submit values.
  - `atomic-object`: `normalizeAtom()` converts scalar values to ObjectBase shape; `handleUniDropdownChange()` + `onUniFilteredDropdownBlur()` handle blur correctly (exact match → patch, canCreate → create, else → reset); `selection` changed from private to public; `override delete()` for signal-aware UI updates
  - `Box-FILTEREDDROPDOWN.html` template: pass `$crud$`, `$if(exprIsUni)$isUni$endif$`, `$if(exprIsTot)$isTot$endif$` so template-level CRUD takes precedence over the interfaces.json lookup
  - `InterfacesJsonService.findSubObject()`: replaced SESSION-specific path parser with a lenient path-segment walker that supports both direct-resource paths and SESSION-based paths

* The atomic-alphanumeric component did not support independent Update and Delete operations: values could not be edited in-place, atoms could not be deleted, and there was no autocomplete to suggest existing values.
  - Rewritten templates with independent C/U/D controls per CRUD flag
  - Browser-native `<datalist>` autocomplete populated from the backend
  - `validateAndUpdate()` rejects unknown atoms when crud-`c` is not permitted
  - `BaseAtomicComponent`: `updateItem()` for non-UNI inline edits (remove old link + add new); `delete()` base implementation that deletes the atom and all its relations; workaround for compiler-generated `CRu+UNI` combination (treated as `cRu`)

* The `box-filtered-dropdown` test project lacked build infrastructure and did not cover all CRUD variants.
  - Added `Dockerfile` (builds with `--crud-defaults cRud`)
  - Extended `main.adl` with inline `setRelation` fields and test scenarios for all CRUD combinations

* Chore: exclude `test/projects/**/.proto/` from git (compiler-generated output, not to be committed)

## v2.0.8 (5 mei 2026)

* Bugfix import: show invariant violation details instead of generic "400 Bad Request" error when population import (in the excel importer) fails due to rule violations

## v2.0.7 (7 apr 2026)

* Documentation: add guide "Configuring Development and Production Environments" explaining `global.debugMode`, `global.productionEnv`, the configuration loading order, all environment variables, and a Docker Compose example for switching between environments
* Documentation: add BOX Template Development Guide for contributors — a comprehensive guide on creating and documenting new BOX templates
* Documentation: add PROPBUTTON Template reference page and expand the Frontend Components reference
* Documentation: extend sidebar navigation with all newly added guides and reference pages
* Add Box-PROPBUTTON template to generated templates
* Add `propbutton-unit-test` test project for testing PROPBUTTON behaviour
* Update `box-filtered-dropdown` test model
* Remove obsolete generated `project.module.ts`
* Dependency: bump phpoffice/phpspreadsheet from 1.29.10 to 1.30.0

## v2.0.6 (7 apr 2026)

* Dockerfile: make compiler image configurable via `ARG COMPILER_IMAGE` (default: `ampersandtarski/ampersand-compiler:20260322`)
* Bugfix execEngineWarshall: fix PHP 8 "Undefined array key" warnings in Warshall algorithm using null-coalescing operator (`?? false`)
* Bugfix logging: cap `FingersCrossedHandler` buffer at 500 entries to prevent memory exhaustion on large Excel imports
* Bugfix Box-FORM/TABLE templates: use `$targetLabel$` instead of `$target$` for "Add existing …" placeholder
* Bugfix BaseBoxComponent: fix stale tap-operators accumulating in dropdown after adding an item; refresh dropdown from scratch; fix filter on nullish data

## v2.0.5 (22 mrt 2026)

* Update Dockerfile: use dedicated `ampersandtarski/ampersand-compiler:20260322` stage instead of direct copy from `ampersandtarski/ampersand:v5.3.2`
* Add attributes sourceLabel and targetLabel to the JSON file for use in the prototype framework.
* Revert ONE-concept plug skip in AmpersandApp (introduced in v2.0.4, caused regression)

## v2.0.5 (18 mrt 2026)

* Update Dockerfile: use dedicated `ampersandtarski/ampersand-compiler:20260317` stage instead of direct copy from `ampersandtarski/ampersand:v5.3.2`
* Bugfix Box-FILTEREDDROPDOWN and Box-SELECT templates: correct `[property]` binding (remove erroneous `.setRelation` property access)
* Revert ONE-concept plug skip in AmpersandApp (introduced in v2.0.4, caused regression)

## v2.0.4 (6 mrt 2026)

* Bugfix: Handle concept ONE correctly — no SQL table, no plug, correct atom id

## v2.0.3 (4 mrt 2026)

* [PR 296](https://github.com/AmpersandTarski/prototype/pull/296) Add `editAsText` mode to the atomic-object component: UNI updatable object fields can now be edited as plain text input

## v2.0.2 (4 mrt 2026)

* [Issue 266](https://github.com/AmpersandTarski/prototype/issues/266) Box-FILTEREDDROPDOWN: refined implementation with TOT/UNI support, improved placeholders, always shows all items from selectFrom
* [Issue 262](https://github.com/AmpersandTarski/prototype/issues/262) Excel importer v2 with Storybook and Cypress tests
* [Issue 268](https://github.com/AmpersandTarski/prototype/issues/268) Fix memory leaks in frontend components

## v2.0.1 (24 aug 2025)

* **Breaking change** [Issue 156](https://github.com/AmpersandTarski/prototype/issues/156) Adapt to introduced namespace in ADL
  * Affects names and labels of all artefacts (concepts, relations, interfaces, rules, views, etc.)
  * Affects metadata from PrototypeContext — update application extensions and running environments accordingly
* [Issue 161](https://github.com/AmpersandTarski/prototype/issues/161) Bugfix ConceptNotDefinedException
* [Issue 180](https://github.com/AmpersandTarski/prototype/issues/180) Bugfix Php warning about undefined array key 'ifcPath'
* [Issue 218](https://github.com/AmpersandTarski/prototype/issues/218) Improve error reporting for exceptions in excel importer
* [Issue 221](https://github.com/AmpersandTarski/prototype/issues/221) Bugfix typescript type object property naming by surrounding view labels with quotes
* Add Box-FILTEREDDROPDOWN template (initial implementation)
* Improve import UI
* Migrate frontend test framework from Karma to Jest; add code coverage reporting
* Add regression tests to automatically check if ADL scripts generate valid backend and frontend files
* Upgrade to Ampersand compiler v5.3
* Align release policy with the Ampersand repository ([Issue 272](https://github.com/AmpersandTarski/prototype/issues/272))

## v1.19.0 (24 jul 2025)

* Maintenance release on v1 branch
* [Issue 246](https://github.com/AmpersandTarski/prototype/issues/246) Bugfix

## v2.0.0-alpha.5 (10 jan 2025)

* Fix php 8.3 compatibility for ResourceEvent

## v2.0.0-alpha.4 (25 dec 2024)

* Fix php 8.3 compatibility
* Dispatch resource events for PUT, PATCH, POST and DELETE actions

## v2.0.0-alpha.3 (3 dec 2024)

* [Issue 210](https://github.com/AmpersandTarski/prototype/issues/210) Bugfix using TableType enum for method to empty a relation population
* Bugfixes for using Flysystem v3

## v2.0.0-alpha.2 (16 nov 2024)

* Update Flysystem library to v3

## v2.0.0-alpha.1 (1 november 2024)

* Library updates (in particular Symfony)
* Refactoring configuration of logger

## v1.18.0 (27 april 2024)

* [Issue 79](https://github.com/AmpersandTarski/prototype/issues/79) Add support for delimited multi value columns in excel importer
* [Issue 115](https://github.com/AmpersandTarski/prototype/issues/115) Bugfix name ConceptNotDefinedException to match class filename
* [Issue 165](https://github.com/AmpersandTarski/prototype/issues/165) Only show warning 'Generated model is changed...'on startup of browser app
* Catch FileNotFoundException and log warning when corresponding file of deleted FileObject is not found on filesystem
* Skip tracking affected relations and concepts for RELATION lastAccess[SESSION*DateTime]
* Add codebase of new developed frontend. Not integrated in building image yet.
  * This is a major change. Justifies major version update to v2.x

## v1.17.0 (24 may 2023)

* [Issue 91](https://github.com/AmpersandTarski/prototype/issues/91) Display errors/exceptions in the frontend that occur before the API ExceptionHandler is initialized. E.g. database connection failure
* [Issue 97](https://github.com/AmpersandTarski/prototype/issues/97) Fix issue with Excel importer date value 0. Improve error message with cell location
* [Issue 100](https://github.com/AmpersandTarski/prototype/issues/100) Add admin API to cleanup metapopulation (i.e. removing interfaces that don't exists anymore)
* Add workflow to automatically trigger documentation update for our landingpage

## v1.16.0 (27 july 2022)

* [Issue 92](https://github.com/AmpersandTarski/prototype/issues/92) Bugfix issue with exec-engine function to merge atoms that not exist (anymore)
* Update to Ampersand compiler v4.7.z

## v1.15.1 (5 may 2022)

* Bugfix default values for new atom

## v1.15.0 (9 apr 2022)

* [Issue 90](https://github.com/AmpersandTarski/prototype/issues/90) Bugfix php warning when logging non-string setting value
* **Backward incompatible changes**
  * Remove Ampersand specific RotatingFileHandler for logger. Logs are written to stderr and stdout by default. Projects can add their own handlers
  * Config 'global.dataPath' must now be an absolute path. Method Settings::getDataDirectory() now returns trailing directory separator
* Bugfix undefined parts (settings and/or extensions) of a settings.yaml file
* Add env variable AMPERSAND_DATA_DIR to set global.dataPath config

## v1.14.1 (6 feb 2022)

* Bugfix wrong return type of method Session::getSessionAccount()

## v1.14.0 (30 jan 2022)

* **Note! Contains backward incompatible changes for projects that extend or customize the backend framework**
* [Issue 70](https://github.com/AmpersandTarski/prototype/issues/70) Improve exec engine error message
* [Issue 88](https://github.com/AmpersandTarski/prototype/issues/88) Initialize model before registering current ampersand model version during reinstall of application
* UI Fix for longer notification (error) messages. Message now overflows on new line
* Add missing parameter and return type declarations for all methods. Remove unneeded docblock comments
* Add class property type declarations. Remove unneeded docblock comments
* Refactor use enums for TableType, RuleType, SrcOrTgt, MenuType, concept TType
* Simplify and unify exception handling
* Remove default response Content-Type header (was 'application/json;charset=utf-8'). Must be set per API (group) seperately
* Remove/refactor global variable $angularApp. Use MenuItemRegistry::addMenuItem() and AmpersandApp::frontend() instead
* Refactor bootstrapping of framework, including API definitions. PHP files with API routes in './bootstrap/api' are bootstrapped automatically

## v1.13.0 (10 dec 2021)

* [Issue 68](https://github.com/AmpersandTarski/prototype/issues/68) Update Docker image to PHP v8.1. Make backend compatible with php 8.x
* **Backward incompatible change** Refactor Resource::all() to return array of Resource instead ResourceList object
* **Backward incompatible change** Remove ArrayAccess methods from Resource class
* Add methods Resource::value() and Resource::values() to replace ArrayAccess methods offsetGet()

## v1.12.0 (2 dec 2021)

* Add transaction reference to AtomEvent and LinkEvent
* Update to Ampersand compiler from v4.5.z to v4.6.z. **Backward incompatible change**. See compiler [releases](https://github.com/AmpersandTarski/Ampersand/releases)

## v1.11.0 (11 nov 2021)

* [Issue 1189](https://github.com/AmpersandTarski/Ampersand/issues/1189) Add support for DEFAULT SRC/TGT atoms for RELATION statement
* [Issue 1208](https://github.com/AmpersandTarski/Ampersand/issues/1208) Fix warning when a reinstall of the database may be needed based on model hash
* Use main branch instead of master
* Update to Ampersand compiler v4.5.z

## v1.10.4 (16 sept 2021)

* [Issue 1170](https://github.com/AmpersandTarski/Ampersand/issues/1170) Rename Concept::inSameClassificationTree to inSameClassificationBranch. Adapt error messages.
* [Issue 1212](https://github.com/AmpersandTarski/Ampersand/issues/1212) Change database collation to utf8mb4_nopad_bin to fix issue with trailing whitespace
* Update build-push to docker hub. We are moving to master branch only, no development anymore
* Fix a warning in the devcontainer

## v1.10.3 (14 aug 2021)

* Bugfix issue with unhandled exception in frontend when API patch returns error
* Bugfix redirect to previous url after navigating manually to login page

## v1.10.2 (12 aug 2021)

* [Issue 993](https://github.com/AmpersandTarski/Ampersand/issues/993) Don't call API to save field when value is unchanged
* Provide more specific error message when file upload failed (e.g. exceeded maximum filesize)

## v1.10.1 (14 jul 2021)

* Library update indicated by dependabot
* Add helper methods to Population class

## v1.10.0 (14 may 2021)

* Remove OAuth module. Should be implementated by applications that use the framework instead.
* Remove frontend package from dist folder. Package is now build every time.
* Update frontend dev libraries (npm update)
* Update backend libraries (composer update)

## v1.9.3 (14 apr 2021)

* [Issue 1155](https://github.com/AmpersandTarski/Ampersand/issues/1155) Fix issue with MrgAtom exec-engine function in case of non-existing atoms
* Hotfix bug introduced in v1.9.2 related to query data optimization

## v1.9.2 (13 apr 2021)

* Fix query data optimization in case of transformation from Atom to Resource. Improves performance by reducing amount of queries significantly.

## v1.9.1 (1 apr 2021)

* [Issue 1151](https://github.com/AmpersandTarski/Ampersand/issues/1151) Bugfix boolean population transformation to database
* [Issue 1152](https://github.com/AmpersandTarski/Ampersand/issues/1152) Handle violation segments for expressions with multiple targets
* Add OAuth2 handler for Microsoft accounts

## v1.9.0 (19 feb 2021)

* [Issue 1103](https://github.com/AmpersandTarski/Ampersand/issues/1103) Adapt templates TABS and FORM: by default don't show 'hamburger' item to nav to other interfaces. Add template attribute 'showNavMenu'
* [Issue 1143](https://github.com/AmpersandTarski/Ampersand/issues/1143) For template TABS change interpretation of hideOnNoRecords from a single TAB to the complete TABSET
* [Issue 1144](https://github.com/AmpersandTarski/Ampersand/issues/1144) For templates TABS and FORM add attribute hideSubOnNoRecords to hide a single sub interface when result set is empty
* [Issue 1146](https://github.com/AmpersandTarski/Ampersand/issues/1146) For template TABLE hide complete table (including title) when attribute hideOnNoRecords is set
* [Issue 1148](https://github.com/AmpersandTarski/Ampersand/issues/1148) Allow exec-engine delpair function to handle multiple src and/or tgt atoms

## v1.8.6 (7 feb 2021)

* Update EasyRdf library to v1.x

## v1.8.5 (28 jan 2021)

* Set content-type to mime type when downloading files using /file api. Let browser determine if content can be loaded in the browser

## v1.8.4 (8 jan 2021)

* Use Ampersand compiler v4.1.3. First time we use an explicit version number instead of development tag
* Meta population installer: cleanup interface atoms from database when they are not defined in the Ampersand model (anymore)

## v1.8.3 (5 jan 2021)

* Bugfix auto create (crudC) for non-ident interface expressions

## v1.8.2 (1 dec 2020)

* Try to create missing data directory
* Remove unused extensions folder from Phan static analysis check
* Update dev dependency Phan to v3.x

## v1.8.1 (1 december 2020)

* Bugfix word-wrap css class

## v1.8.0 (30 november 2020)

* **Breaking change**: OAuthLogin module is not an extension anymore, but built in the framework.
  * Changes are required in configuration files, see [readme](./config/README.md)
  * Implemented state token to prevent CSRF
  * Removed whole CA certificates stuff, because this is already provided and configured by the php-apache docker image
* [Issue 1125](https://github.com/AmpersandTarski/Ampersand/issues/1125) Use UUIDs when automatically creating atom identifiers instead of a timestamp
* Bugfix link to population exporter API
* Add administrator api functionality to regenerate atom identifiers for all concepts or a specific concept

## v1.7.1 (9 november 2020)

* [Issue 1104](https://github.com/AmpersandTarski/Ampersand/issues/1104) Built-in template revisions
* Add `hideOnNoRecords` functionality to TABS template

## v1.7.0 (12 august 2020)

* [Issue 1070](https://github.com/AmpersandTarski/Ampersand/issues/1070) Don't pick up database configurations from Ampersand compiler anymore
* [Issue 1096](https://github.com/AmpersandTarski/Ampersand/issues/1096) Show more usefull error message when composer autoloader file can not be found
* [Issue 1097](https://github.com/AmpersandTarski/Ampersand/issues/1097) Implement file system interface to allow for other storage solutions
* [Issue 1098](https://github.com/AmpersandTarski/Ampersand/issues/1098) Implementation of event dispatcher. Started with add/del atom and link and transaction related events
* Removed Hook class implementation. Replaced by event dispatcher

## v1.6.1 (24 july 2020)

* [Issue 1067](https://github.com/AmpersandTarski/Ampersand/issues/1067) Update CI scripts. Add script to build-push to Docker Hub instead of Github package repository
* Update to PHP version 7.4
* Update cacert.pem file for OAuthLogin extension. Automatically download latest version during Docker build

## v1.6.0 (18 july 2020)

* Introduction of BOX attributes functionality
  * See [readme about templates](./templates/README.md)
  * Template `FORM` replaces `ROWS`, `ROWSNL`, `HROWS`, `HROWSNL`
  * Template `TABLE` replaces `COLS`, `SCOLS`, `COLSNL`, `HCOLS` and `SHCOLS`
  * Template `RAW` replaces `DIV`, `CDIV`, `RDIV`

## v1.5.1 (12 may 2020)

* Upgrade unmaintained phpexcel package to newer library phpoffice/phpspreadsheet
* Allow to configure database username and password using environment variables

## v1.5.0 (21 april 2020)

* [Issue 1009](https://github.com/AmpersandTarski/Ampersand/issues/1009) Fix 404 session not found when session is expired
* Bugfix issue due to not taking into account [php's short circuit evaluation](https://stackoverflow.com/questions/5694733/does-php-have-short-circuit-evaluation)
* Bugfix uncaught AccessDeniedException for patches on top-level interface atoms
* Improve stack trace. Now also showing trace of previous errors/exceptions
* Add config for setting data dir (needed for containerizing Ampersand backend application). Uploads folder is now fixed relative to data folder
* Add option to set certain configurations via environment variables. Starting with AMPERSAND_DEBUG_MODE, AMPERSAND_PRODUCTION_MODE, AMPERSAND_DBHOST and AMPERSAND_SERVER_URL, AMPERSAND_DBNAME
* Simplify ways to specify configurations. Removed recent option of environment folder structure (was introduced in v1.4.0)
* OAuthLogin extension: allow to specify urls in config file relative to global.serverURL
* Bugfix. When loading configuration files, first load extensions and after that additional config files
* Add devcontainer configuration to repository
* Don't use php's $_SESSION records anymore. This doesn't fit with containerized design priciples like process disposability principle

## v1.4.0 (3 january 2020)

* Bugfix issue with API interfaces shown in UI to solve signal violations. Caused by wrongly placed parentheses.
* Add sort values for all BOX templates that start with the char 'S' (for SORT). Instead of only for the SCOLS, SHCOLS and SPCOLS templates.
* [Issue 1005](https://github.com/AmpersandTarski/Ampersand/issues/1005) Bugfix deadlock due to un-defined interfaces
* [Issue 426](https://github.com/AmpersandTarski/Ampersand/issues/426) Add support for optimized VIEW expression queries using injection of _SRCATOM
* Add Dockerfile to build Ampersand prototype framework image that can be used by containerized prototype apps
* Improve configuration of prototype for different environments (dev/prod/...). See [readme](./config/README.md)
* Simplify logging. Log to stdout and stderr to work with containerized prototype apps
* Add logs for add/rm/del atom and add/del links
* Add CI using Github Actions to build docker image and perform php static analysis using phan
* [Issue 940](https://github.com/AmpersandTarski/Ampersand/issues/940) Remove company logos from footer
* [Issue 951](https://github.com/AmpersandTarski/Ampersand/issues/951) Refresh page after role (de)select
* [Issue 983](https://github.com/AmpersandTarski/Ampersand/issues/983) Increase default timeout for installing the application to 5 min
* [Issue 1016](https://github.com/AmpersandTarski/Ampersand/issues/1016) Fix for invariant violation in metapopulation that will be resolved by initial population. Installing application is now in a single transaction

## v1.3.0 (15 july 2019)

* Bugfix error message in case of network/connection error
* Many bugfixes (see commit history)
* Implement dynamic RBAC. Accessible interfaces for a given role are now queries from database instead of generated json files

## v1.2.0 (30 april 2019)

* [Issue 787](https://github.com/AmpersandTarski/Ampersand/issues/787) Remove header in interface templates ROWS, HROWS, ROWSNL, HROWSNL. Delete templates ROWSNH (no header)
* [Issue 487](https://github.com/AmpersandTarski/Ampersand/issues/487) Allow application meta-model export in OWL language (first partial implementation)
* [Issue 447](https://github.com/AmpersandTarski/Ampersand/issues/447) Fix issue with certain interface labels that interfere with Restangular method names
* [Issue 583](https://github.com/AmpersandTarski/Ampersand/issues/583) Mark required fields in interfaces (implemented in all atomic/leaf templates)
* [Issue 578](https://github.com/AmpersandTarski/Ampersand/issues/578) Implement meta-model (and meat grinder) for navigation menu
* [Issue 900](https://github.com/AmpersandTarski/Ampersand/issues/900) Bugfix redirect after session login timeout
* [Issue 905](https://github.com/AmpersandTarski/Ampersand/issues/905) Legacy browser support. Added [Babeljs](https://babeljs.io/) transpiler
* Move initialization of all object definitions (Rule, Role, Concept, Relation, etc) to Model class
* Add functionality to export subset of population

## v1.1.1 (21 january 2019)

* Hotfix: bug in delete query when removing multiple links at once

## v1.1.0 (18 january 2019)

* **Major refactoring of backend implementation of prototype framework**
* Minimum requirement of php version >= 7.1 (was >= 7.0)
* Update OAuthLogin extension: use Linkedin API v2, because v1 is phases out by 2019-03-01. Note! in project config file the linkedin 'apiUrl' must be updated to: "https://api.linkedin.com/v2/emailAddress?q=members&projection=(elements*(handle~))'
* [Issue 866](https://github.com/AmpersandTarski/Ampersand/issues/866) Automatically reload javascript resources when needed
* [Issue 792](https://github.com/AmpersandTarski/Ampersand/issues/792) Support for TXT in interface definitions
* [Issue 819](https://github.com/AmpersandTarski/Ampersand/issues/819) Refactor initialization phase of Ampersand application. Config -> Init -> Session -> Run
* [Issue 802](https://github.com/AmpersandTarski/Ampersand/issues/802) Little Things In Prototoypes/Frontend
* [Issue 829](https://github.com/AmpersandTarski/Ampersand/issues/829) Fix issue with database initialization
* Don't automatically create database table. Installer is required.
* Remove dependency injection container for AmpersandApp (for now)
* Move Monolog dependency from Logger class to localsettings
* [Issue 823](https://github.com/AmpersandTarski/Ampersand/issues/823) Add option to ignore invariant violations for default population.
* [Issue 822](https://github.com/AmpersandTarski/Ampersand/issues/822) Fix importer flag on error/invariant violations
* Fix issue with session that timed out after default expiration time of 24 min regardless of user activity.
* Security fix: renew session id after login.
* Interfaces defined with API keyword (as synonym for INTERFACE) are filtered out in navigation menu and don't have UI artefacts (view+controller) anymore
* Improve logging of php errors
* [Issue 395](https://github.com/AmpersandTarski/Ampersand/issues/395) Add ExecEngine termination command
* [Issue 143](https://github.com/AmpersandTarski/Ampersand/issues/143) Introduction of service runs (special kind of exec engines that must be called explicitly)

## v1.0.1 (27 july 2018)

Several bugfixes. See commit messages.

## v1.0.0 (26 june 2018)

Initial version of Ampersand prototype framework in its own repository. Earlier the complete prototype framework was included (zipped) in the [Ampersand generator](https://github.com/AmpersandTarski/Ampersand). As of this release the prototype framework, including a PHP backend and a HTML/JS frontend implementation are maintained in a [seperate repository](https://github.com/AmpersandTarski/Prototype). This enables us to add automated tests and CI/CD more easily. For more background see related issue [Ampersand #756](https://github.com/AmpersandTarski/Ampersand/issues/756).
