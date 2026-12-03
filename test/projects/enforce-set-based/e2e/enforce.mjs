/**
 * Regression test for the set-based repair of ENFORCE rules (Ampersand#1762).
 *
 * The installer runs the ExecEngine over the initial population of model/main.adl. With a
 * compiler from v6.2.0 on, every rule of an ENFORCE says in rules.json which relation it
 * maintains, and the ExecEngine repairs it with one statement per table. The spec reads the
 * export after the install and requires:
 *   1. sameGroup (a table of its own) holds exactly inGroup;inGroup~ - I, so the pairs were
 *      added and the stale pair (i1, i4) was removed;
 *   2. firstGroup (a column of the table of Item) holds exactly inGroup, so the stale value
 *      of i6 was replaced;
 *   3. tagged holds exactly inGroup;inGroup~;tag, including the tag "a;b", which the
 *      pair-by-pair repair could not store (InsPair splits its arguments on ";");
 *   4. evaluate/all reports no violated invariant.
 *
 * Run via `test/run-regression.sh enforce-set-based`.
 */
const baseUrl = process.env.PROTOTYPE_URL ?? 'http://localhost';
let failures = 0;

// A detail comes from the server, so it is printed on one line without control characters.
const oneLine = (text) => String(text).replaceAll(/[\u0000-\u001f\u007f]/g, ' ');
const byText = (a, b) => a.localeCompare(b);

function check(label, ok, detail) {
  if (ok) {
    console.log('✓ %s', label);
  } else {
    console.log('✗ %s: %s', label, oneLine(detail));
    failures += 1;
  }
}

async function getJson(path) {
  const res = await fetch(`${baseUrl}/api/v1/${path}`);
  if (!res.ok) throw new Error(`GET ${path}: HTTP ${res.status} ${await res.text()}`);
  return res.json();
}

function pairsOf(exported, relation) {
  const rel = (exported.links ?? []).find((r) => (r.relation ?? r.name ?? '').split('[')[0] === relation);
  return (rel?.links ?? []).map((l) => `${l.src}|${l.tgt}`).toSorted(byText);
}

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

try {
  const exported = await getJson('admin/exporter/export/all');
  const inGroup = pairsOf(exported, 'inGroup').map((p) => p.split('|'));
  const tag = pairsOf(exported, 'tag').map((p) => p.split('|'));

  const expectSame = [];
  for (const [a, g] of inGroup) {
    for (const [b, h] of inGroup) if (g === h && a !== b) expectSame.push(`${a}|${b}`);
  }
  const expectTagged = new Set();
  for (const [a, g] of inGroup) {
    for (const [b, h] of inGroup) {
      if (g !== h) continue;
      for (const [c, t] of tag) if (c === b) expectTagged.add(`${a}|${t}`);
    }
  }

  const sameGroup = pairsOf(exported, 'sameGroup');
  check('sameGroup = inGroup;inGroup~ - I', same(sameGroup, expectSame.toSorted(byText)), JSON.stringify(sameGroup));
  check('the stale pair (i1, i4) is gone', !sameGroup.includes('i1|i4'), JSON.stringify(sameGroup));

  const firstGroup = pairsOf(exported, 'firstGroup');
  check('firstGroup = inGroup', same(firstGroup, inGroup.map((p) => p.join('|')).toSorted(byText)), JSON.stringify(firstGroup));

  const tagged = pairsOf(exported, 'tagged');
  check('tagged = inGroup;inGroup~;tag', same(tagged, [...expectTagged].toSorted(byText)), JSON.stringify(tagged));
  check('a tag with ";" is stored', tagged.includes('i5|a;b'), JSON.stringify(tagged));

  const evaluation = await getJson('admin/ruleengine/evaluate/all');
  const invariants = evaluation.invariants ?? [];
  check('no violated invariant', invariants.length === 0, JSON.stringify(invariants));
} catch (e) {
  check('the spec ran', false, e.message);
}

console.log(failures === 0 ? 'PASS' : `FAIL (${failures})`);
process.exit(failures === 0 ? 0 : 1);
