/**
 * Regression test for prototype#599 and prototype#625: a cleanup and install of the meta population removes
 * the access that an earlier model granted to an interface that still exists, and keeps the access that
 * the model defines.
 *
 * Model: test/projects/stale-interface-access (Decisions FOR Decider, Overview FOR Reader, Agenda for everyone).
 * The spec puts the stale pairs (Decisions, Any) in ifcRoles and Overview in isPublic,
 * then runs the steps the Artefactenkaart runs on a model change (Werkplaats#350):
 * metapopulation/cleanup, metapopulation/install and admin/import of populations.json.
 * After each step it compares ifcRoles, isPublic and isAPI with the pairs of the model.
 * Run: test/run-regression.sh stale-interface-access
 */
import { execSync } from 'node:child_process';
import { assert, baseUrl, container, failureCount, oneLine } from '../../../spec-support/browser-spec.mjs';

const api = `${baseUrl}/api/v1`;
const IFC_ROLES = 'PrototypeContext.ifcRoles[PrototypeContext.Interface*PrototypeContext.Role]';
const IS_PUBLIC = 'PrototypeContext.isPublic[PrototypeContext.Interface*PrototypeContext.Interface]';
const IS_API = 'PrototypeContext.isAPI[PrototypeContext.Interface*PrototypeContext.Interface]';

// A session of its own, with a cookie, so that its active role persists between calls
function session() {
  let cookie = '';
  return async (method, path, body) => {
    const res = await fetch(`${api}/${path}`, {
      method,
      headers: { 'Content-Type': 'application/json', ...(cookie ? { Cookie: cookie } : {}) },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
    const setCookie = res.headers.get('set-cookie');
    if (setCookie) {
      cookie = setCookie.split(';')[0];
    }
    const text = await res.text();
    let json = null;
    try {
      json = JSON.parse(text);
    } catch {
      json = null;
    }
    return { status: res.status, json, text };
  };
}

const admin = session();
const reader = session();

// The pairs in the database of the three relations that say who may use an interface, as "src tgt", sorted
async function access() {
  const res = await admin('GET', 'admin/exporter/export/all');
  assert(res.status === 200, `the population is exported (HTTP ${res.status})`);
  const of = (signature) => {
    const block = (res.json?.links ?? []).find((l) => l.relation === signature);
    return (block?.links ?? []).map((p) => `${p.src} ${p.tgt}`).sort();
  };
  return { ifcRoles: of(IFC_ROLES), isPublic: of(IS_PUBLIC), isAPI: of(IS_API) };
}

// Upload a population file that is already in the container, as the Artefactenkaart does
function upload(file) {
  const out = execSync(
    `docker exec ${container} curl -s -w ' HTTP %{http_code}' -F file=@${file} http://localhost/api/v1/admin/import`,
  ).toString();
  console.log('  import:', oneLine(out).slice(-200));
  return out.endsWith('HTTP 200');
}

function same(expected, actual, what) {
  const e = JSON.stringify(expected);
  const a = JSON.stringify(actual);
  assert(e === a, `${what} (expected ${e}, got ${a})`);
}

async function sameAccess(expected, when) {
  const actual = await access();
  for (const relation of ['ifcRoles', 'isPublic', 'isAPI']) {
    same(expected[relation], actual[relation], `${when}, ${relation} holds exactly the pairs of the model`);
  }
}

async function status(visitor, ifc) {
  return (await visitor('GET', `resource/SESSION/1/${ifc}`)).status;
}

console.log('\n▶ The model grants Decisions to Decider, Overview to Reader and Agenda to everyone');
const model = await access();
// The other pairs belong to the interfaces of PrototypeContext itself
const ofThisModel = (ps) => ps.filter((p) => /^(Decisions|Overview|Agenda) /.test(p));
same(['Agenda Any', 'Decisions Decider', 'Overview Reader'], ofThisModel(model.ifcRoles), 'ifcRoles of this model after the full install');
same(['Agenda Agenda'], model.isPublic, 'isPublic after the full install');
assert(model.isAPI.length > 0, `isAPI holds the APIs of PrototypeContext (got ${JSON.stringify(model.isAPI)})`);

await reader('GET', 'app/navbar');
const roles = await reader('PATCH', 'app/roles', [{ id: 'Reader', active: true }]);
assert(roles.status === 200, `the session activates Reader (HTTP ${roles.status})`);
assert((await status(reader, 'Decisions')) === 403, 'a Reader cannot open Decisions');
assert((await status(reader, 'Overview')) === 200, 'a Reader opens Overview');
assert((await status(reader, 'Agenda')) === 200, 'a Reader opens Agenda');

console.log('\n▶ The database holds the access of an earlier model');
const stale = execSync(`docker exec ${container} mktemp --suffix=.json`).toString().trim();
const staleJson = JSON.stringify({
  atoms: [],
  links: [
    { relation: IFC_ROLES, links: [{ src: 'Decisions', tgt: 'Any' }] },
    { relation: IS_PUBLIC, links: [{ src: 'Overview', tgt: 'Overview' }] },
  ],
});
execSync(`docker exec -i ${container} sh -c 'cat > ${stale}'`, { input: staleJson });
assert(upload(stale), 'the stale pairs are imported');
execSync(`docker exec ${container} rm -f ${stale}`);
const withStale = await access();
assert(withStale.ifcRoles.includes('Decisions Any'), `the stale pair (Decisions, Any) is in ifcRoles (got ${JSON.stringify(withStale.ifcRoles)})`);
same(['Agenda Agenda', 'Overview Overview'], withStale.isPublic, 'the stale pair is in isPublic');
assert((await status(reader, 'Decisions')) === 200, 'with the stale pair a Reader opens Decisions');

console.log('\n▶ metapopulation/cleanup alone removes the stale pairs and keeps the pairs of the model');
const cleanup = await admin('GET', 'admin/installer/metapopulation/cleanup');
assert(cleanup.status === 200, `the cleanup succeeds (HTTP ${cleanup.status}: ${oneLine(cleanup.text).slice(0, 200)})`);
// One pair of the model is not in the database at this point:
// while Overview was public, rule EquivalenceDelRoles replaced (Overview, Reader) by (Overview, Any).
const leftOfModel = { ...model, ifcRoles: model.ifcRoles.filter((p) => p !== 'Overview Reader') };
await sameAccess(leftOfModel, 'after the cleanup, but for (Overview, Reader)');
assert((await status(reader, 'Decisions')) === 403, 'after the cleanup a Reader cannot open Decisions');
assert((await status(reader, 'Agenda')) === 200, 'after the cleanup a Reader still opens Agenda, without an import');

console.log('\n▶ metapopulation/install alone puts back what the model defines');
const install = await admin('GET', 'admin/installer/metapopulation/install');
assert(install.status === 200, `the install succeeds (HTTP ${install.status}: ${oneLine(install.text).slice(0, 200)})`);
await sameAccess(model, 'after the install');
assert((await status(reader, 'Decisions')) === 403, 'a Reader cannot open Decisions again');
assert((await status(reader, 'Overview')) === 200, 'a Reader opens Overview again, without an import');

console.log('\n▶ A cleanup of a database that equals the model changes nothing');
const second = await admin('GET', 'admin/installer/metapopulation/cleanup');
assert(second.status === 200, `the cleanup succeeds (HTTP ${second.status}: ${oneLine(second.text).slice(0, 200)})`);
await sameAccess(model, 'after a second cleanup');
assert((await status(reader, 'Overview')) === 200, 'a Reader still opens Overview');
assert((await status(reader, 'Agenda')) === 200, 'a Reader still opens Agenda');

console.log('\n▶ The import of populations.json, the third step of the Artefactenkaart, changes nothing');
assert(upload('/var/www/backend/generics/populations.json'), 'populations.json is imported');
await sameAccess(model, 'after the import');

console.log('\n▶ New atom ids for every concept leave the roles and the interfaces as they are');
// A role and an interface are known to the framework by their atom id, so these concepts are skipped
const regenerate = await admin('GET', 'admin/utils/regenerate-all-atom-ids');
assert(regenerate.status === 200, `the regeneration succeeds (HTTP ${regenerate.status}: ${oneLine(regenerate.text).slice(0, 200)})`);
await sameAccess(model, 'after the regeneration');
assert((await status(reader, 'Overview')) === 200, 'a Reader still opens Overview');

console.log('\n▶ An install without the initial population grants the access of the model');
// The meta population is the part of the model that says who may use an interface,
// so an install that skips the initial population still imports it.
const metaOnly = await admin('GET', 'admin/installer?defaultPop=false');
assert(metaOnly.status === 200, `the install succeeds (HTTP ${metaOnly.status}: ${oneLine(metaOnly.text).slice(0, 200)})`);
await sameAccess(model, 'after the install without the initial population');
const fresh = session();
await fresh('GET', 'app/navbar');
const freshRoles = await fresh('PATCH', 'app/roles', [{ id: 'Reader', active: true }]);
assert(freshRoles.status === 200, `a new session activates Reader (HTTP ${freshRoles.status})`);
assert((await status(fresh, 'Overview')) === 200, 'a Reader opens Overview');
assert((await status(fresh, 'Agenda')) === 200, 'a Reader opens Agenda');
assert((await status(fresh, 'Decisions')) === 403, 'a Reader cannot open Decisions');

process.exit(failureCount() === 0 ? 0 : 1);
