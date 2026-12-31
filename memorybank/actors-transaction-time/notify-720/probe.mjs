/**
 * Probe for compiler 7.2.0 with the framework side of prototype#639 (setRulesToMaintain takes every rule with a
 * violationType): points 1 to 5 of the request of the compiler session, with the door (PROBE_MODE=door) and
 * without it (PROBE_MODE=nodoor). PROBE_DB names the database container. It prints "OBS <mode> <key>: <value>"
 * lines and judges nothing; the expectation is in the key, after "expect".
 */
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { baseUrl, dockerClient } from '/Users/stef/git/PrototypeFramework-ampersand7/test/spec-support/browser-spec.mjs';

const MODE = process.env.PROBE_MODE ?? 'door';
const DB = process.env.PROBE_DB;
const show = (x) => JSON.stringify(x);
const obs = (key, value) => console.log(`OBS ${MODE} ${key}: ${typeof value === 'string' ? value : show(value)}`);
const actorId = (subject) => createHash('sha256').update(subject).digest('hex').slice(0, 32);

/** A browser with a cookie of its own; headers play the door. */
function browser(headers = {}) {
  const b = {
    cookie: null,
    headers,
    async api(path, opts = {}) {
      const resp = await fetch(`${baseUrl}/api/v1/${path}`, {
        ...opts,
        headers: { 'Content-Type': 'application/json', ...(b.cookie ? { Cookie: b.cookie } : {}), ...b.headers },
      });
      const setCookie = resp.headers.get('set-cookie');
      if (setCookie) b.cookie = setCookie.split(';')[0];
      const text = await resp.text();
      let body = null;
      try {
        body = JSON.parse(text);
      } catch {
        body = null;
      }
      return { status: resp.status, body, text };
    },
    sessionId: () => (b.cookie ?? '').split('=')[1] ?? null,
    /** The signals of this session: per rule, the messages of its violations. */
    async signals() {
      const n = await b.api('app/notifications');
      return (n.body?.signals ?? []).map((s) => ({
        rule: s.ruleName ?? s.name ?? s.label ?? '?',
        messages: (s.violations ?? []).map((v) => String(v.message)),
      }));
    },
    async rows(ifc) {
      const r = await b.api(`resource/SESSION/1/${ifc}`);
      if (r.body === null || r.status !== 200) return [];
      return Array.isArray(r.body) ? r.body : [r.body];
    },
    async roles() {
      const nav = await b.api('app/navbar');
      return (nav.body?.sessionRoles ?? []).map((r) => `${r.id}${r.active ? '*' : ''}`);
    },
    async activate(role) {
      const nav = await b.api('app/navbar');
      const roles = (nav.body?.sessionRoles ?? []).map((r) => ({ ...r, active: r.id === role }));
      const resp = await b.api('app/roles', { method: 'PATCH', body: show(roles) });
      return { status: resp.status, roles: await b.roles() };
    },
    async newRequest(owner) {
      const made = await b.api('resource/SESSION/1/NewRequest', { method: 'POST', body: show(owner ? { Owner: owner } : {}) });
      return { committed: made.body?.isCommitted ?? false, id: made.body?.content?._id_ ?? null, status: made.status };
    },
  };
  return b;
}
const atDoor = (user, groups) => browser({ 'X-Auth-Request-User': user, 'X-Auth-Request-Groups': groups });

/** The rules whose signals to this session name the request; the framework shortens long ids, so compare on a prefix. */
const about = (signals, id) =>
  signals.filter((s) => s.messages.some((m) => m.includes(String(id).slice(0, 20)))).map((s) => s.rule).sort();
/** The violations in the database, with the session each arose in. */
function violations() {
  const out = execFileSync(dockerClient(), ['exec', DB, 'mariadb', '-uroot', '-pampersand', '-N', '-B', 'notify', '-e',
    'SELECT "Violation", COALESCE("PrototypeContext.aroseIn", \'NULL\') FROM "Violation"'], { encoding: 'utf8' });
  return out.trim().split('\n').filter(Boolean).map((line) => line.split('\t'));
}
/** The violations of a request as an interface shows them to a session, joined with the database. */
async function arisen(viewer, id) {
  const db = new Map(violations());
  const result = {};
  for (const ifc of ['Missing', 'Pending']) {
    const row = (await viewer.rows(ifc)).find((r) => r.Request?._id_ === id);
    result[ifc] = row ? { exists: true, aroseIn: db.get(row._id_) ?? 'not in table' } : { exists: false };
  }
  return result;
}
const shortSession = (s) => (s && s !== 'NULL' ? `${s.slice(0, 6)}…` : s);

const anon1 = browser();
const anon2 = browser();
obs('roles of anon1', await anon1.roles());
obs('roles of anon2', await anon2.roles());
if (MODE === 'nodoor') {
  obs('anon2 makes Employee active (maintains hasAmount)', await anon2.activate('Employee'));
}

// Point 2 and 1: a violation caused by an anonymous session
const r1 = await anon1.newRequest();
obs('anon1 makes r1 without amount', r1);
obs('P2 expect [hasAmount]: rules of anon1 about r1', about(await anon1.signals(), r1.id));
obs('P1+P2 expect []: rules of anon2 (active role maintains hasAmount) about r1', about(await anon2.signals(), r1.id));
const viewer = MODE === 'door' ? atDoor('erin', 'Employee') : anon1;
const a1 = await arisen(viewer, r1.id);
obs('control: aroseIn of the violation of r1 equals the session of anon1', {
  exists: a1.Missing.exists, aroseIn: shortSession(a1.Missing.aroseIn), anon1: shortSession(anon1.sessionId()),
  equal: a1.Missing.aroseIn === anon1.sessionId(),
});

if (MODE === 'door') {
  const erin = viewer;
  const bob = atDoor('bob', 'Employee');
  const vic = atDoor('vic', 'Visitor');
  obs('roles of erin, bob, vic', [await erin.roles(), await bob.roles(), await vic.roles()]);
  obs('actors of erin, vic', [(await erin.rows('Me'))[0]?._id_ === actorId('erin'), (await vic.rows('Me'))[0]?._id_ === actorId('vic')]);

  // Point 3: role work and actor work for a logged-in session
  obs('P3 expect [hasAmount]: rules of erin (Employee) about r1, caused by anon1', about(await erin.signals(), r1.id));

  // Point 4 and 5: vic, logged in, causes violations that lie with Employee and with erin
  const r2 = await vic.newRequest(actorId('erin'));
  obs('P4 vic makes r2, owned by erin, without amount: the transaction', r2);
  const a2 = await arisen(erin, r2.id);
  obs('P4 expect exists and NULL: the violations of r2 and their aroseIn', {
    Missing: { ...a2.Missing, aroseIn: shortSession(a2.Missing.aroseIn) },
    Pending: { ...a2.Pending, aroseIn: shortSession(a2.Pending.aroseIn) },
  });
  obs('P5 expect []: rules of vic (Visitor, the causer) about r2', about(await vic.signals(), r2.id));
  obs('P3 expect [approved, hasAmount]: rules of erin about r2 (approved lies with her actor, no role)', about(await erin.signals(), r2.id));
  obs('P3 expect [hasAmount]: rules of bob (Employee) about r2', about(await bob.signals(), r2.id));

  // Point 5: erin, logged in, causes a violation of approved that lies with bob
  const r3 = await erin.newRequest(actorId('bob'));
  obs('erin makes r3, owned by bob, without amount', r3);
  obs('P5 expect [hasAmount]: rules of erin (causer; hasAmount by her role) about r3', about(await erin.signals(), r3.id));
  obs('P3 expect [approved, hasAmount]: rules of bob about r3', about(await bob.signals(), r3.id));
  obs('P1 expect []: rules of anon2 (Anonymous maintains hasAmount) about r2 and r3', [about(await anon2.signals(), r2.id), about(await anon2.signals(), r3.id)]);
  const a3 = await arisen(bob, r3.id);
  obs('P4 expect NULL: aroseIn of the violations of r3', [shortSession(a3.Missing.aroseIn), shortSession(a3.Pending.aroseIn)]);
} else {
  // Point 1 without the door: a second anonymous session with each role active in turn
  for (const role of ['Employee', 'Anonymous', 'Visitor']) {
    const switched = await anon2.activate(role);
    obs(`P1 expect []: anon2 with ${role} active (${switched.status} ${show(switched.roles)}) about r1`, about(await anon2.signals(), r1.id));
  }
  obs('P2 expect [hasAmount]: anon1 after anon2 switched roles, about r1', about(await anon1.signals(), r1.id));
}
const all = violations();
obs('violations in the table, and how many have an aroseIn', { total: all.length, withAroseIn: all.filter(([, s]) => s !== 'NULL').length });
process.exit(0);
