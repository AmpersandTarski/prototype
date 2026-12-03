# enforce-set-based

**Guards:** that the ExecEngine repairs the rules of an `ENFORCE` statement with set-based SQL
(Ampersand#1762): after the install, a relation in a table of its own, a relation in a column of a
concept table and a relation whose tag contains `;` hold exactly the pairs of their `ENFORCE`,
stale pairs are gone, and no invariant is violated.

The model `model/main.adl` puts a stale pair in `sameGroup` and a stale value in `firstGroup`,
and gives item `i4` the tag `a;b`, which the pair-by-pair repair stopped at
(`InsPair() expects 5 arguments, but you have provided 6`).
The installer runs the ExecEngine over that population, so the spec (`e2e/enforce.mjs`) only reads the
export and compares every maintained relation with its term, computed from `inGroup` and `tag`.

Run it with:

```bash
test/run-regression.sh enforce-set-based
```

The project needs a compiler from v6.3.0 on, whose `rules.json` says which relation a rule of an
`ENFORCE` maintains; with an older compiler the ExecEngine repairs pair by pair and the tag `a;b` fails.
