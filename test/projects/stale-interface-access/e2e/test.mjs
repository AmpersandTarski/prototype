/**
 * Regression test for prototype#599: a cleanup and install of the meta population removes the access
 * that an earlier model granted to an interface that still exists.
 *
 * Model: test/projects/stale-interface-access (Decisions FOR Decider, Overview FOR Reader).
 * The spec puts the stale pairs (Decisions, Any) in ifcRoles and Overview in isPublic,
 * then runs the steps the Artefactenkaart runs on a model change (Werkplaats#350):
 * metapopulation/cleanup, metapopulation/install and admin/import of populations.json.
 * Run: test/run-regression.sh stale-interface-access
 */
import { execSync } from 'node:child_process';
import { assert, baseUrl, container, failureCount, oneLine } from '../../../spec-support/browser-spec.mjs';

const api = `${baseUrl}/api/v1`;
const IFC_ROLES = 'PrototypeContext.ifcRoles[PrototypeContext.Interface*PrototypeContext.Role]';
const IS_PUBLIC = 'PrototypeContext.isPublic[PrototypeContext.Interface*PrototypeContext.Interface]';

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

// The pairs of one relation in the database, as "src tgt", sorted
async function pairs(signature) {
  const res = await admin('GET', 'admin/exporter/export/all');
  assert(res.status === 200, `the population is exported (HTTP ${res.status})`);
  const block = (res.json?.links ?? []).find((l) => l.relation === signature);
  return (block?.links ?? []).map((p) => `${p.src} ${p.tgt}`).sort();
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

console.log('\n▶ The model grants Decisions to Decider only');
const modelRoles = await pairs(IFC_ROLES);
// The other pairs belong to the interfaces of PrototypeContext itself
const ofThisModel = (ps) => ps.filter((p) => p.startsWith('Decisions ') || p.startsWith('Overview '));
same(['Decisions Decider', 'Overview Reader'], ofThisModel(modelRoles), 'ifcRoles of Decisions and Overview after the full install');
same([], await pairs(IS_PUBLIC), 'isPublic after the full install');

await reader('GET', 'app/navbar');
const roles = await reader('PATCH', 'app/roles', [{ id: 'Reader', active: true }]);
assert(roles.status === 200, `the session activates Reader (HTTP ${roles.status})`);
assert((await reader('GET', 'resource/SESSION/1/Decisions')).status === 403, 'a Reader cannot open Decisions');
assert((await reader('GET', 'resource/SESSION/1/Overview')).status === 200, 'a Reader opens Overview');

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
const staleRoles = await pairs(IFC_ROLES);
assert(staleRoles.includes('Decisions Any'), `the stale pair (Decisions, Any) is in ifcRoles (got ${JSON.stringify(staleRoles)})`);
same(['Overview Overview'], await pairs(IS_PUBLIC), 'the stale pair is in isPublic');
assert((await reader('GET', 'resource/SESSION/1/Decisions')).status === 200, 'with the stale pair a Reader opens Decisions');

console.log('\n▶ metapopulation/cleanup alone removes the stale pairs');
const cleanup = await admin('GET', 'admin/installer/metapopulation/cleanup');
assert(cleanup.status === 200, `the cleanup succeeds (HTTP ${cleanup.status}: ${oneLine(cleanup.text).slice(0, 200)})`);
assert(!(await pairs(IFC_ROLES)).includes('Decisions Any'), 'after the cleanup (Decisions, Any) is gone');
same([], await pairs(IS_PUBLIC), 'after the cleanup isPublic is empty');

console.log('\n▶ metapopulation/install and the import of populations.json rebuild the model');
const install = await admin('GET', 'admin/installer/metapopulation/install');
assert(install.status === 200, `the install succeeds (HTTP ${install.status}: ${oneLine(install.text).slice(0, 200)})`);
assert(upload('/var/www/backend/generics/populations.json'), 'populations.json is imported');
same(modelRoles, await pairs(IFC_ROLES), 'ifcRoles holds exactly the pairs of the model');
same([], await pairs(IS_PUBLIC), 'isPublic holds exactly the pairs of the model');
assert((await reader('GET', 'resource/SESSION/1/Decisions')).status === 403, 'a Reader cannot open Decisions again');
assert((await reader('GET', 'resource/SESSION/1/Overview')).status === 200, 'a Reader still opens Overview');

process.exit(failureCount() === 0 ? 0 : 1);
