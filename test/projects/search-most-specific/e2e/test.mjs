/**
 * Regression test for prototype#578: a full-text search result offers only the interfaces
 * on the most specific concepts among those that can open it.
 * And for prototype#597: a result gets the most specific concept that holds its atom,
 * also when the matching relation is declared on a generalisation.
 *
 * Model: test/projects/search-most-specific (C ISA B ISA A, D ISA A, H ISA G; interface As
 * on A, Bs and BsCompact on B, Ds on D, Hs on H; nothing on C and G).
 * Run: test/run-regression.sh search-most-specific
 */
const baseUrl = `${process.env.PROTOTYPE_URL ?? 'http://localhost'}/api/v1`;

let failures = 0;
let cookie = '';

async function call(path, init = {}) {
  const res = await fetch(`${baseUrl}/${path}`, {
    ...init,
    headers: { 'Content-Type': 'application/json', ...(cookie ? { Cookie: cookie } : {}), ...(init.headers ?? {}) },
  });
  const setCookie = res.headers.get('set-cookie');
  if (setCookie) {
    cookie = setCookie.split(';')[0];
  }
  return res.json();
}

function check(expected, actual, what) {
  const e = JSON.stringify(expected);
  const a = JSON.stringify(actual);
  if (e === a) {
    console.log(`  ✅ ${what} (= ${a})`);
  } else {
    console.error(`  ❌ ${what} (expected ${e}, got ${a})`);
    failures++;
  }
}

// The interface ids of the single result for a term, sorted, and the concept of that result.
async function search(term) {
  const body = await call(`search?q=${encodeURIComponent(term)}`);
  return {
    count: body.results.length,
    concept: body.results[0]?.conceptId,
    ifcs: (body.results[0]?._ifcs_ ?? []).map((ifc) => ifc.id).sort(),
  };
}

// Every result for a term as "<atom> <concept> <interfaces>", sorted.
async function searchAll(term) {
  const body = await call(`search?q=${encodeURIComponent(term)}`);
  return body.results
    .map((r) => `${r._id_} ${r.conceptId} ${(r._ifcs_ ?? []).map((ifc) => ifc.id).sort().join(',')}`)
    .sort();
}

await call('app/navbar');

console.log('=== without the role Reader, no interface opens any atom, so nothing is found ===');
check([], await searchAll('Deltaword'), 'results for Deltaword');
check([], await searchAll('Zetaword'), 'results for Zetaword');

await call('app/roles', { method: 'PATCH', body: JSON.stringify([{ id: 'Reader', active: true }]) });

console.log('=== a result of the specific concept B shows the interfaces on B, not the one on A ===');
const b = await search('Betaword');
check(1, b.count, 'one result');
check('B', b.concept, 'result concept');
check(['Bs', 'BsCompact'], b.ifcs, 'interfaces offered');

console.log('=== a result of C, which has no interface of its own, shows those of its nearest generalisation B ===');
const c = await search('Gammaword');
check(1, c.count, 'one result');
check('C', c.concept, 'result concept');
check(['Bs', 'BsCompact'], c.ifcs, 'interfaces offered');

console.log('=== a result of the general concept A keeps its own interface ===');
const a = await search('Alphaword');
check(1, a.count, 'one result');
check('A', a.concept, 'result concept');
check(['As'], a.ifcs, 'interfaces offered');

console.log('=== #597: a relation on A finds atoms of B and D under their own concept and interfaces ===');
check(['b2 B Bs,BsCompact', 'd1 D Ds'], await searchAll('Deltaword'), 'results');

console.log('=== #597: an atom of C found through A gets the interfaces of its nearest generalisation B ===');
check(['c2 C Bs,BsCompact'], await searchAll('Epsilonword'), 'results');

console.log('=== #597: a relation on G, which no interface opens, finds the atom in H and not the one only in G ===');
check(['h1 H Hs'], await searchAll('Zetaword'), 'results');

process.exit(failures === 0 ? 0 : 1);
