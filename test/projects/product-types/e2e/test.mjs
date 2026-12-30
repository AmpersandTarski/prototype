/**
 * Regression test for product types (Ampersand 7.0.0, prototype#631).
 *
 * Run: test/run-regression.sh product-types
 *
 * The compiler puts a unique index over the components of a product type in database.sql, so the database refuses a
 * second row with the same components. The framework reports that refusal as a violation of the identity rule of the
 * concept and rolls the transaction back, as it does for any invariant: through the API of an interface and through
 * an import of a population.
 */
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { assert, baseUrl, failureCount, repoRoot } from '../../../spec-support/browser-spec.mjs';

const show = (x) => JSON.stringify(x);

// ---- The identity rule, as the compiler generated it --------------------------------------

const generics = join(repoRoot, 'backend', 'generics');
const concepts = JSON.parse(readFileSync(join(generics, 'concepts.json'), 'utf8'));
const rules = JSON.parse(readFileSync(join(generics, 'rules.json'), 'utf8'));
const shortage = concepts.find((c) => c.name === 'Shortage');
const identityRule = rules.invariants.find((r) => r.name === shortage?.identityRule);
/** The message with which the framework reports a violation of a rule (Rule::getViolationMessage). */
const identityMessage = identityRule && (identityRule.message || `Violation of rule '${identityRule.label}'`);

// ---- A client with a session ---------------------------------------------------------------

let cookie = null;
async function api(path, opts = {}) {
  const resp = await fetch(`${baseUrl}/api/v1/${path}`, {
    ...opts,
    headers: { ...(opts.body instanceof FormData ? {} : { 'Content-Type': 'application/json' }), ...(cookie ? { Cookie: cookie } : {}) },
  });
  const setCookie = resp.headers.get('set-cookie');
  if (setCookie) cookie = setCookie.split(';')[0];
  const text = await resp.text();
  let body = null;
  try {
    body = JSON.parse(text);
  } catch {
    body = null;
  }
  return { status: resp.status, body, text };
}
/** Compares two texts, for a sort that does not depend on the default ordering. */
const byText = (a, b) => String(a).localeCompare(String(b));
const rows = async () => {
  const body = (await api('resource/SESSION/1/Shortages')).body;
  return Array.isArray(body) ? body : [];
};
const labels = async () => (await rows()).map((r) => r._label_).sort(byText);

/**
 * Whether a response is a rolled-back transaction that reports the identity rule, and nothing else: the other rules are
 * not judged on a state without the refused write. An interface answers 200, as for any broken invariant; an import
 * answers 400, as for any import that does not commit (PopulationController).
 */
function refusedByIdentity(resp, status = 200) {
  const invariants = resp.body?.notifications?.invariants ?? [];
  return resp.status === status && resp.body?.isCommitted === false
    && invariants.length > 0 && invariants.every((i) => i.ruleMessage === identityMessage);
}
const why = (resp) => `HTTP ${resp.status}: ${show(resp.body?.notifications?.invariants ?? resp.text.slice(0, 300))}`;

console.log('▶ The identity rule of the product type');
assert(Array.isArray(shortage?.components) && shortage.components.map((c) => c.name).join() === 'order,product',
  `concepts.json names the components of Shortage (got ${show(shortage?.components)})`);
assert(identityRule !== undefined, `and the identity rule that they make (got ${show(shortage?.identityRule)})`);

console.log('▶ A product type in an interface');
assert(show(await labels()) === show(['(o1, bolts)', '(o1, nuts)']), `the interface shows the two shortages by their components (got ${show(await labels())})`);

const made = await api('resource/SESSION/1/EditShortages', { method: 'POST', body: show({ Order: 'o1', Product: 'washers' }) });
assert(made.body?.isCommitted === true, `a shortage is made with its components in one request (got ${why(made)})`);
assert(show(await labels()) === show(['(o1, bolts)', '(o1, nuts)', '(o1, washers)']), `and the interface shows it (got ${show(await labels())})`);

console.log('▶ A duplicate through the API');
const duplicate = await api('resource/SESSION/1/EditShortages', { method: 'POST', body: show({ Order: 'o1', Product: 'bolts' }) });
assert(refusedByIdentity(duplicate), `a third shortage with order o1 and product bolts is refused with the message of the identity rule (got ${why(duplicate)})`);
assert((await rows()).length === 3, `and the database still holds three rows (got ${(await rows()).length})`);

const s2 = (await rows()).find((r) => r._label_ === '(o1, nuts)')?._id_;
const changed = await api(`resource/SESSION/1/EditShortages/${s2}`, { method: 'PATCH', body: show([{ op: 'replace', path: 'Product', value: 'bolts' }]) });
assert(refusedByIdentity(changed), `a shortage whose product changes into that of another is refused in the same way (got ${why(changed)})`);
assert(show(await labels()) === show(['(o1, bolts)', '(o1, nuts)', '(o1, washers)']), `and keeps its product (got ${show(await labels())})`);

console.log('▶ A duplicate through an import');
const population = {
  atoms: [{ concept: 'Shortage', atoms: ['s8', 's9'] }],
  links: [
    { relation: 'order[Shortage*Order]', links: [{ src: 's8', tgt: 'o2' }, { src: 's9', tgt: 'o2' }] },
    { relation: 'product[Shortage*Product]', links: [{ src: 's8', tgt: 'bolts' }, { src: 's9', tgt: 'bolts' }] },
  ],
};
const fd = new FormData();
fd.append('file', new Blob([show(population)]), 'population.json');
const imported = await api('admin/import', { method: 'POST', body: fd });
assert(refusedByIdentity(imported, 400), `a population with two shortages with the same components is refused with the message of the identity rule (got ${why(imported)})`);
assert((await rows()).length === 3, `and nothing of it is imported (got ${show(await labels())})`);

const single = { ...population, atoms: [{ concept: 'Shortage', atoms: ['s8'] }], links: population.links.map((l) => ({ ...l, links: l.links.slice(0, 1) })) };
const fd2 = new FormData();
fd2.append('file', new Blob([show(single)]), 'population.json');
const one = await api('admin/import', { method: 'POST', body: fd2 });
assert(one.body?.isCommitted === true && (await rows()).length === 4, `a population with one such shortage is imported (got ${why(one)})`);

console.log('▶ Duplicates in transactions that run at the same time');
{
  // Each request without a cookie has a session of its own, so the transactions run side by side. The database decides
  // which one has the row; the others are refused with the message of the identity rule, and none with an error.
  const before = (await rows()).length;
  const attempts = await Promise.all(Array.from({ length: 6 }, async () => {
    const resp = await fetch(`${baseUrl}/api/v1/resource/SESSION/1/EditShortages`, {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: show({ Order: 'o2', Product: 'nuts' }),
    });
    const text = await resp.text();
    let body = null;
    try {
      body = JSON.parse(text);
    } catch {
      body = null;
    }
    return { status: resp.status, body, text };
  }));
  const won = attempts.filter((a) => a.body?.isCommitted === true);
  const refused = attempts.filter((a) => refusedByIdentity(a));
  const other = attempts.filter((a) => !won.includes(a) && !refused.includes(a)).map(why);
  assert(won.length === 1 && refused.length === 5,
    `of six simultaneous requests for the shortage (o2, nuts) one commits and five are refused with the message of the identity rule (got ${won.length} committed, ${refused.length} refused, other: ${show(other)})`);
  assert((await rows()).length === before + 1, `and the database holds one row more (got ${(await rows()).length - before})`);
}

const failures = failureCount();
console.log(failures === 0 ? '\nAll product type checks passed' : `\n${failures} product type check(s) failed`);
process.exit(failures === 0 ? 0 : 1);
