/**
 * What the specs of notify-per-session and notify-per-session-off share: a session behind or without the door,
 * the rules whose signals a session gets about a request, and the column aroseIn of the table Violation.
 */
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { container, dockerClient, sessionClient } from '../../spec-support/browser-spec.mjs';

const show = (x) => JSON.stringify(x);
/** The rule of a signal; a signal names its rule only by the rule's message (UserLogger::addSignal). */
const ruleOf = { 'A request has no amount yet.': 'hasAmount', 'An owned request awaits approval.': 'approved' };

/** The atom of the actor of a visitor, as the door makes it (Door::actorId). */
export const actorId = (subject) => createHash('sha256').update(subject).digest('hex').slice(0, 32);

/** A session of its own; with a subject and groups it comes through the door as that visitor. */
export function session(subject, groups) {
  const client = sessionClient(subject ? { 'X-Auth-Request-User': subject, 'X-Auth-Request-Groups': groups } : {});
  const s = {
    api: client.api,
    /** The headers of every request; a spec that sets the headers of the door makes the same session a visitor. */
    headers: client.headers,
    async roles() {
      const nav = await s.api('app/navbar');
      return (nav.body?.sessionRoles ?? []).map((r) => `${r.id}${r.active ? '*' : ''}`);
    },
    async activate(role) {
      const nav = await s.api('app/navbar');
      const roles = (nav.body?.sessionRoles ?? []).map((r) => ({ ...r, active: r.id === role }));
      return (await s.api('app/roles', { method: 'PATCH', body: show(roles) })).status;
    },
    async rows(ifc) {
      const r = await s.api(`resource/SESSION/1/${ifc}`);
      if (r.body === null || r.status !== 200) return [];
      return Array.isArray(r.body) ? r.body : [r.body];
    },
    async newRequest(owner) {
      const made = await s.api('resource/SESSION/1/NewRequest', { method: 'POST', body: show(owner ? { Owner: owner } : {}) });
      return { committed: made.body?.isCommitted === true, id: made.body?.content?._id_ ?? null, status: made.status };
    },
    /** The rules whose signals this session gets about a request; the framework shortens long ids, so compare on a prefix. */
    async about(id) {
      const n = await s.api('app/notifications');
      return (n.body?.signals ?? [])
        .filter((sig) => (sig.violations ?? []).some((v) => String(v.message).includes(String(id).slice(0, 20))))
        .map((sig) => ruleOf[String(sig.message).trim()] ?? String(sig.message))
        .sort((a, b) => a.localeCompare(b));
    },
  };
  return s;
}

/** Per violation in the database: whether a session is in its column aroseIn. */
function sql(statement) {
  const db = container.replace(/-prototype$/, '-db');
  return execFileSync(dockerClient(), ['exec', db, 'mariadb', '-uroot', '-pampersand', '-N', '-B', 'notify', '-e', statement],
    { encoding: 'utf8' });
}
function arisenInSession() {
  const out = sql('SELECT "Violation", "PrototypeContext.aroseIn" IS NOT NULL FROM "Violation"');
  return new Map(out.trim().split('\n').filter(Boolean).map((line) => line.split('\t')).map(([v, b]) => [v, b === '1']));
}

/**
 * Lets the session in which the violation of hasAmount of a request arose expire, as if it had been idle for longer
 * than session.expirationTime: its last access moves to the year 2000. The next request of that session meets an
 * expired session, and the next new session collects it as garbage.
 */
export async function expireSessionOf(viewer, id) {
  const row = (await viewer.rows('Missing')).find((r) => r.Request?._id_ === id);
  const violation = row?._id_ ?? '';
  if (!/^[\w.:-]+$/.test(violation)) throw new Error(`no violation of hasAmount for ${id}`);
  sql(`UPDATE "SESSION" SET "PrototypeContext.lastAccess" = '2000-01-01 00:00:00' WHERE "SESSION" =
    (SELECT "PrototypeContext.aroseIn" FROM "Violation" WHERE "Violation" = '${violation}')`);
}

/** The violations of a request, as the interfaces Missing and Pending show them to a session, with or without a session in aroseIn. */
export async function violationsOf(viewer, id) {
  const db = arisenInSession();
  const result = {};
  for (const ifc of ['Missing', 'Pending']) {
    const row = (await viewer.rows(ifc)).find((r) => r.Request?._id_ === id);
    result[ifc] = row ? { exists: true, aroseInSession: db.get(row._id_) ?? null } : { exists: false };
  }
  return result;
}
