/**
 * Regression test for prototype#578: a full-text search result offers only the interfaces
 * on the most specific concepts among those that can open it.
 *
 * Model: test/projects/search-most-specific (C ISA B ISA A; interface As on A,
 * interfaces Bs and BsCompact on B, nothing on C).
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

await call('app/navbar');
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

process.exit(failures === 0 ? 0 : 1);
