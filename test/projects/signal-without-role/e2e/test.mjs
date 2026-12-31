/**
 * Regression test for a rule that no role maintains, whose violations a statement SIGNAL places with actors
 * (Ampersand 7.1.0).
 *
 * Run: test/run-regression.sh signal-without-role
 *
 * The rule approved has `SIGNAL approved TO SRC;approver`, and approver is not total. A violation lies with the
 * approver of its request; a request without an approver would give a violation that lies with nobody, and the
 * invariant PrototypeContext.actorForApproved refuses that. The spec plays the proxy in front of the application,
 * as the spec of test/projects/actors does, so that a visitor has an actor.
 */
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { assert, baseUrl, failureCount, repoRoot } from '../../../spec-support/browser-spec.mjs';

const show = (x) => JSON.stringify(x);
const byText = (a, b) => String(a).localeCompare(String(b));

// ---- The rules, as the compiler generated them ---------------------------------------------

const generics = join(repoRoot, 'backend', 'generics');
const rules = JSON.parse(readFileSync(join(generics, 'rules.json'), 'utf8'));
const roles = JSON.parse(readFileSync(join(generics, 'roles.json'), 'utf8'));
const actorFor = rules.invariants.find((r) => r.name === 'PrototypeContext.actorForApproved');
/** The message with which the framework reports a violation of a rule (Rule::getViolationMessage). */
const actorForMessage = actorFor && (actorFor.message || `Violation of rule '${actorFor.label}'`);

// ---- Visitors behind the proxy -------------------------------------------------------------

/** A browser with a session of its own, behind the proxy, as the given visitor in the given groups. */
function visitor(subject, groups) {
  let cookie = null;
  const headers = { 'X-Auth-Request-User': subject, 'X-Auth-Request-Groups': groups };
  const user = {
    async api(path, opts = {}) {
      const resp = await fetch(`${baseUrl}/api/v1/${path}`, {
        ...opts,
        headers: { 'Content-Type': 'application/json', ...(cookie ? { Cookie: cookie } : {}), ...headers },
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
    },
    get: (path) => user.api(path).then((r) => r.body),
    post: (path, body) => user.api(path, { method: 'POST', body: show(body) }),
    async rows(ifc) {
      const body = await user.get(`resource/SESSION/1/${ifc}`);
      if (body === null) return [];
      return Array.isArray(body) ? body : [body];
    },
    /** The signals that this session gets, as app/notifications gives them. */
    async signals() {
      return (await user.get('app/notifications'))?.signals ?? [];
    },
    async actor() {
      return (await user.rows('Me'))[0]?._id_ ?? null;
    },
  };
  return user;
}

const asList = (field) => {
  if (Array.isArray(field)) return field;
  return field ? [field] : [];
};
/** Every violation of approved: its request and the actors and roles it lies with. */
async function work(user) {
  return (await user.rows('AllWork')).map((row) => ({
    request: row.Request?._id_ ?? null,
    actors: asList(row.Lies_32_with).map((x) => x._id_).sort(byText),
    roles: asList(row.Roles).map((x) => x._id_).sort(byText),
  }));
}
const of = (w, request) => w.filter((v) => v.request === request);
const why = (resp) => `HTTP ${resp.status}: ${show(resp.body?.notifications?.invariants ?? resp.text.slice(0, 300))}`;

console.log('▶ The rule that no role maintains');
assert(rules.signals.some((r) => r.name === 'approved'), 'approved is a process rule in rules.json');
assert(!roles.some((r) => (r.maintains ?? []).includes('approved')), `and no role maintains it (got ${show(roles.map((r) => [r.name, r.maintains]))})`);
assert(actorFor !== undefined, 'the compiler made the invariant PrototypeContext.actorForApproved');

console.log('▶ The installation');
{
  const installed = await fetch(`${baseUrl}/api/v1/admin/installer`);
  const text = await installed.text();
  assert(installed.status === 200, `an installation that judges the invariants succeeds (got HTTP ${installed.status}: ${text.slice(0, 300)})`);
}

const bob = visitor('bob', 'Employee');
const bobId = await bob.actor();
assert(typeof bobId === 'string', `a visitor with a role of the script has an actor (got ${show(bobId)})`);

console.log('▶ The violation of the initial population');
{
  const w = of(await work(bob), 'r1');
  assert(w.length === 1 && show(w[0].actors) === show(['basket']) && w[0].roles.length === 0,
    `the violation of r1 lies with the actor basket and with no role (got ${show(w)})`);
}

console.log('▶ A request with an approver');
let r2 = null;
{
  const made = await bob.post('resource/SESSION/1/Requests', { Approver: bobId });
  r2 = made.body?.content?._id_ ?? null;
  assert(made.body?.isCommitted === true && typeof r2 === 'string', `a request with an approver is made (got ${why(made)})`);
  const w = of(await work(bob), r2);
  assert(w.length === 1 && show(w[0].actors) === show([bobId]) && w[0].roles.length === 0,
    `its violation lies with the approver, and with no role (got ${show(w)})`);
  assert(of(await bob.rows('MyApprovals').then((rows) => rows.map((x) => ({ request: x.Request?._id_ }))), r2).length === 1,
    'the approver finds it among his own work');
}

console.log('▶ A request without an approver');
{
  const before = (await bob.rows('Requests')).length;
  const made = await bob.post('resource/SESSION/1/Requests', {});
  const invariants = made.body?.notifications?.invariants ?? [];
  assert(made.body?.isCommitted === false && invariants.length > 0 && invariants.every((i) => i.ruleMessage === actorForMessage),
    `a request without an approver is refused with the message of actorForApproved only (got ${why(made)})`);
  assert((await bob.rows('Requests')).length === before, 'and the request is not kept');
}

console.log('▶ Who gets a signal of approved');
{
  const signals = await bob.signals();
  const ofApproved = signals.filter((s) => s.ruleName === 'approved' || show(s).includes('awaits approval'));
  console.log(`  observation: the approver Bob gets ${ofApproved.length} signal(s) of approved: ${show(ofApproved).slice(0, 300)}`);
  console.log(`  observation: all signals of Bob: ${show(signals).slice(0, 300)}`);
}

process.exit(failureCount() > 0 ? 1 : 0);
