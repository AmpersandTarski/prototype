/**
 * Probe for the proof notify-per-session (prototype#639), points B3 to B6 of the request of the compiler session.
 * PROBE_MODE=door: the door is on (AMPERSAND_DOOR=proxy); PROBE_MODE=nodoor: the door is off.
 * PROBE_EXPIRY: the session.expirationTime in backend/config/project.yaml, in seconds.
 * It prints observations as lines "OBS <key>: <value>" and judges nothing.
 */
import { baseUrl } from '/Users/stef/git/PrototypeFramework-ampersand7/test/spec-support/browser-spec.mjs';

const MODE = process.env.PROBE_MODE ?? 'door';
const EXPIRY = Number(process.env.PROBE_EXPIRY ?? 20);
const show = (x) => JSON.stringify(x);
const obs = (key, value) => console.log(`OBS ${MODE} ${key}: ${typeof value === 'string' ? value : show(value)}`);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

/** A browser whose cookie the probe can read. */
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
    async signals() {
      const n = await b.api('app/notifications');
      return (n.body?.signals ?? []).flatMap((s) => (s.violations ?? []).map((v) => v.message));
    },
    async rows(ifc) {
      const r = await b.api(`resource/SESSION/1/${ifc}`);
      if (r.body === null || r.status !== 200) return { status: r.status, rows: [] };
      return { status: r.status, rows: Array.isArray(r.body) ? r.body : [r.body] };
    },
    async roles() {
      const nav = await b.api('app/navbar');
      return (nav.body?.sessionRoles ?? []).map((r) => `${r.id}${r.active ? '*' : ''}`);
    },
    async newRequest() {
      const made = await b.api('resource/SESSION/1/NewRequest', { method: 'POST', body: '{}' });
      return { committed: made.body?.isCommitted, id: made.body?.content?._id_ ?? null, status: made.status };
    },
  };
  return b;
}
const proxied = (user, groups) => browser({ 'X-Auth-Request-User': user, 'X-Auth-Request-Groups': groups });
/** Whether a list of signal messages names a request; the framework shortens long ids, so compare on a prefix. */
const names = (messages, id) => messages.some((m) => String(m).includes(String(id).slice(0, 20)));
/** The violation of a request in the interface Arisen, with the session it arose in. */
async function arisen(b, id) {
  const { status, rows } = await b.rows('Arisen');
  const row = rows.find((r) => r.Request?._id_ === id);
  return { status, found: row !== undefined, aroseIn: row ? (row.Arose_32_in?._id_ ?? row.Arose_32_in ?? null) : null };
}

const anon1 = browser();
const anon2 = browser();
const employee = MODE === 'door' ? proxied('erin', 'Employee') : browser();
const visitor = MODE === 'door' ? proxied('vic', 'Visitor') : null;

obs('roles anon1 at first request', await anon1.roles());
if (MODE === 'nodoor') {
  obs('roles of a second session', await anon2.roles());
}
const a = await anon1.newRequest();
obs('anon1 makes a request without amount', a);
obs('B3 anon1 gets its signal', names(await anon1.signals(), a.id));
obs('B3 anon2 gets that signal', names(await anon2.signals(), a.id));
if (MODE === 'nodoor') {
  const nav = await anon2.api('app/navbar');
  const roles = (nav.body?.sessionRoles ?? []).map((r) => ({ ...r, active: r.id === 'Employee' }));
  const switched = await anon2.api('app/roles', { method: 'PATCH', body: show(roles) });
  obs('B5 anon2 makes Employee its active role', { status: switched.status, roles: await anon2.roles() });
  obs('B5 anon2, with Employee active, gets the signal of anon1', names(await anon2.signals(), a.id));
}
if (MODE === 'door') {
  obs('B2 employee (role Employee, maintains hasAmount) gets it', names(await employee.signals(), a.id));
  obs('B2 visitor (role Visitor, logged in, does not maintain) gets it', names(await visitor.signals(), a.id));
  obs('visitor has an actor', (await visitor.rows('Me')).rows.length === 1);
}

// B6: the atom of SESSION in aroseIn, as an interface shows it to another session
const seen = await arisen(anon2, a.id);
obs('B6 anon1 session cookie', anon1.sessionId());
obs('B6 aroseIn of the violation of anon1, as anon2 reads it in Arisen', seen);
obs('B6 aroseIn equals the cookie of anon1', seen.aroseIn !== null && seen.aroseIn === anon1.sessionId());
if (seen.aroseIn) {
  const thief = browser();
  thief.cookie = `${anon1.cookie.split("=")[0]}=${seen.aroseIn}`;
  obs('B6 a browser with that value as its cookie gets the signal of anon1', names(await thief.signals(), a.id));
}

if (MODE === 'door') {
  // B4 (door): the same session presents a visitor afterwards
  const before = anon1.sessionId();
  anon1.headers = { 'X-Auth-Request-User': 'vera', 'X-Auth-Request-Groups': 'Visitor' };
  const signalsAfter = await anon1.signals();
  obs('B4 session id unchanged after the visitor logs in at the door', anon1.sessionId() === before);
  obs('B4 the session now has an actor', (await anon1.rows('Me')).rows.length === 1);
  obs('B4 it still gets the signal it caused', names(signalsAfter, a.id));
  obs('B4 aroseIn of the violation afterwards', (await arisen(employee, a.id)).aroseIn);
  anon1.headers = {};
}

// B3, end of a session: a session that caused a violation expires, and a new session collects the garbage
const anon3 = browser();
const c = await anon3.newRequest();
obs('anon3 makes a request without amount', c);
obs('B3 anon3 gets its signal', names(await anon3.signals(), c.id));
const oldId = anon3.sessionId();
const anon4 = browser();
const d = await anon4.newRequest();
obs('anon4 makes a request without amount', d);
const oldId4 = anon4.sessionId();
await sleep((EXPIRY + 5) * 1000);
// B4 (resetSession): the expired session anon3 comes back first; the middleware resets it, as a login of SIAM does
const back = await anon3.signals();
obs('B4 resetSession: the session id changed', anon3.sessionId() !== oldId);
obs('B4 resetSession: the session gets the signal it caused before', names(back, c.id));
const fresh = MODE === 'door' ? proxied('erin', 'Employee') : browser();
await fresh.api('app/navbar'); // a new session starts, which deletes the expired sessions
for (const [who, id] of [['anon3 (reset)', c.id], ['anon4 (expired, gc)', d.id]]) {
  const after = await arisen(fresh, id);
  obs(`B3 after the end of ${who}: the violation exists`, after.found);
  obs(`B3 after the end of ${who}: its aroseIn`, after.aroseIn);
}
const back4 = await anon4.signals();
obs('B3 anon4 comes back after gc: same session id', anon4.sessionId() === oldId4);
obs('B3 anon4 comes back after gc: it gets the signal it caused before', names(back4, d.id));
process.exit(0);
