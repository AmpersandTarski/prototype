/**
 * Regression test for actors and the places of violations (Ampersand#1802, OK-41 and OK-42, Ampersand 7.0.0).
 *
 * Run: test/run-regression.sh actors
 *
 * The spec plays the proxy and the identity service, as the spec of test/projects/door does. As
 * the proxy it sends the headers that oauth2-proxy would send: who the visitor is, which groups
 * they are in, and their name and e-mail address. As the identity service it signs a bearer token.
 *
 * Every user below is a browser of its own, so each has a session of its own. What a user sees is
 * what the API gives that session: the signals in app/notifications and the rows of an interface.
 */
import { createServer } from 'node:http';
import { createHash, generateKeyPairSync, sign } from 'node:crypto';
import { assert, baseUrl, failureCount } from '../../../spec-support/browser-spec.mjs';

const ISSUER = 'http://host.docker.internal:9473';
const AUDIENCE = 'http://actors.test';

// ---- The identity service ------------------------------------------------------------------

const b64url = (data) => Buffer.from(data).toString('base64url');
const { privateKey, publicKey } = generateKeyPairSync('rsa', { modulusLength: 2048 });
// A key of its own name for every run, as an identity service gives a rotated key: the application
// keeps the keys it fetched, and fetches them again for a name it does not know.
const KEY_ID = `actors-key-${Date.now()}`;
const jwk = { ...publicKey.export({ format: 'jwk' }), kid: KEY_ID, alg: 'RS256', use: 'sig' };

function token(claims) {
  const now = Math.floor(Date.now() / 1000);
  const payload = { iss: ISSUER, aud: AUDIENCE, iat: now, exp: now + 600, ...claims };
  const head = b64url(JSON.stringify({ alg: 'RS256', typ: 'JWT', kid: jwk.kid }));
  const body = b64url(JSON.stringify(payload));
  const signature = sign('RSA-SHA256', Buffer.from(`${head}.${body}`), privateKey);
  return `${head}.${body}.${b64url(signature)}`;
}

const identityService = createServer((req, res) => {
  res.setHeader('Content-Type', 'application/json');
  if (req.url === '/.well-known/openid-configuration') {
    res.end(JSON.stringify({ issuer: ISSUER, jwks_uri: `${ISSUER}/.well-known/jwks.json` }));
  } else if (req.url === '/.well-known/jwks.json') {
    res.end(JSON.stringify({ keys: [jwk] }));
  } else {
    res.statusCode = 404;
    res.end('{}');
  }
});
await new Promise((resolve) => identityService.listen(9473, '0.0.0.0', resolve));

// ---- Users ---------------------------------------------------------------------------------

/** A browser with a session of its own, which sends the given headers with every request. */
function browser(headers = {}) {
  let cookie = null;
  const user = {
    headers,
    async api(path, opts = {}) {
      const resp = await fetch(`${baseUrl}/api/v1/${path}`, {
        ...opts,
        headers: { 'Content-Type': 'application/json', ...(cookie ? { Cookie: cookie } : {}), ...user.headers },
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
    patch: (path, ops) => user.api(path, { method: 'PATCH', body: JSON.stringify(ops) }),
    post: (path) => user.api(path, { method: 'POST', body: '{}' }),
    /** The rows of an interface at the session; a UNI interface gives one row or none. */
    async rows(ifc) {
      const body = await user.get(`resource/SESSION/1/${ifc}`);
      return body === null ? [] : Array.isArray(body) ? body : [body];
    },
    /** The messages of the signals that this session sees. */
    async signals() {
      const body = await user.get('app/notifications');
      return (body?.signals ?? []).flatMap((s) => (s.violations ?? []).map((v) => v.message ?? JSON.stringify(v)))
        .concat((body?.signals ?? []).filter((s) => !s.violations).map((s) => JSON.stringify(s)));
    },
    /** Work in one of the roles of the session. */
    async activate(role) {
      const nav = await user.get('app/navbar');
      const roles = (nav?.sessionRoles ?? []).map((r) => ({ ...r, active: r.id === role }));
      return user.api('app/roles', { method: 'PATCH', body: JSON.stringify(roles) });
    },
    async actor() {
      return (await user.rows('Me'))[0]?._id_ ?? null;
    },
  };
  return user;
}

/** A user behind the proxy. */
const proxied = (subject, groups, name) =>
  browser({
    'X-Auth-Request-User': subject,
    'X-Auth-Request-Groups': groups,
    'X-Auth-Request-Email': `${subject}@example.org`,
    'X-Auth-Request-Preferred-Username': name,
  });

/** Compares two texts, for a sort that does not depend on the default ordering. */
const byText = (a, b) => String(a).localeCompare(String(b));
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const show = (x) => JSON.stringify(x);

/** The atoms in a field of a row, sorted. */
const asList = (field) => {
  if (Array.isArray(field)) return field;
  return field ? [field] : [];
};
const ids = (field) => asList(field).map((x) => x._id_).sort(byText);

/** The roles that maintain the rule approved: Approver and Auditor say so, and Senior is ISA Approver. */
const APPROVERS = ['Approver', 'Auditor', 'Senior'];

/** Every violation of a rule, with the actors and the roles it lies with, who caused it, when it arose and whether it is taken. */
async function work(user, rule) {
  const out = [];
  for (const row of await user.rows('AllWork')) {
    if (!row._id_.startsWith(`VIOL_${rule}_`)) continue;
    out.push({
      id: row._id_,
      actors: ids(row.Lies_32_with),
      roles: ids(row.Roles),
      causer: row.Causer?._id_ ?? null,
      arose: row.Arose ?? null,
      taken: row.Taken === true,
    });
  }
  return out;
}

/** The place of a violation: the actors it lies with, then the roles. */
const place = (v) => ({ actors: v?.actors ?? null, roles: v?.roles ?? null });

/** The requests in the rows of an interface whose rows are violations. */
const requestsOf = (rows) => rows.map((row) => row.Request?._id_).sort(byText);

/** A moment as PHP writes it with date(DATE_ISO8601), or as the database gives it back. */
const isMoment = (s) => typeof s === 'string' && /^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}/.test(s);

const committed = (resp) => resp.body?.isCommitted === true;
const why = (resp) => show(resp.body?.notifications?.invariants ?? resp.text.slice(0, 300));

try {
  const alice = proxied('alice', 'Employee', 'Alice');
  const erin = proxied('erin', 'Employee', 'Erin');
  const bob = proxied('bob', 'Approver', 'Bob');
  const carol = proxied('carol', 'Approver', 'Carol');
  const sam = proxied('sam', 'Senior', 'Sam');

  console.log('▶ Who the session is');
  {
    const anonymous = browser();
    assert(same(await anonymous.rows('Me'), []), 'a visitor who presents nothing has no actor');

    const me = await alice.rows('Me');
    assert(me.length === 1, `a visitor who logs in has one actor (got ${me.length})`);
    assert(me[0]?.Name === 'Alice' && me[0]?.Email === 'alice@example.org',
      `whose name and e-mail address come from the request (got ${show([me[0]?.Name, me[0]?.Email])})`);
    assert(/^[0-9a-f]{32}$/.test(me[0]?._id_ ?? '') && !me[0]._id_.includes('alice'),
      `and whose atom is an identifier that does not hold the name (got ${me[0]?._id_})`);

    const again = proxied('alice', 'Employee', 'Alice');
    assert((await again.actor()) === me[0]?._id_, 'a second session of the same visitor has the same actor');
    assert((await erin.actor()) !== me[0]?._id_, 'and another visitor has another actor');

    const stranger = proxied('mallory', 'Hacker', 'Mallory');
    assert((await stranger.actor()) === null, 'a visitor without a role of the script has no actor');
  }
  const [aliceId, bobId, carolId, samId] = [await alice.actor(), await bob.actor(), await carol.actor(), await sam.actor()];

  console.log('▶ Work from the initial population');
  {
    const w = await work(alice, 'approved');
    assert(w.length === 1 && same(place(w[0]), { actors: [], roles: APPROVERS }) && w[0].causer === null,
      `the request of the initial population lies with the roles that maintain the rule and has no causer (got ${show(w)})`);
    assert(isMoment(w[0]?.arose), `and the moment at which it arose (got ${show(w[0]?.arose)})`);
  }

  console.log('▶ Work that lies with a role');
  const created = await alice.post('resource/SESSION/1/NewRequest');
  const r1 = created.body?.content?._id_;
  {
    assert(committed(created) && typeof r1 === 'string', `Alice makes a request (got ${created.status})`);
    const row = (await alice.rows('NewRequest')).find((r) => r._id_ === r1);
    assert(row?.Requested_32_by?._id_ === aliceId, `the application records that Alice made it (got ${show(row?.Requested_32_by)})`);

    const w = await work(alice, 'hasAmount');
    assert(w.length === 1 && same(place(w[0]), { actors: [], roles: ['Employee'] }) && w[0].causer === aliceId,
      `the request without an amount lies with the role Employee, and Alice caused it (got ${show(w)})`);
    assert(isMoment(w[0]?.arose), `the violation knows when it arose (got ${show(w[0]?.arose)})`);
    assert((await alice.signals()).some((m) => m.includes(r1) && m.includes('no amount')), 'Alice sees it');
    assert((await erin.signals()).some((m) => m.includes(r1) && m.includes('no amount')), 'and so does her colleague Erin, who has the same role');
    assert(!(await bob.signals()).some((m) => m.includes('no amount')), 'an approver does not');

    const patched = await alice.patch(`resource/SESSION/1/NewRequest/${r1}`, [{ op: 'replace', path: 'Amount', value: 25 }]);
    assert(committed(patched), 'Alice fills in the amount');
    assert(same(await work(alice, 'hasAmount'), []), 'and the violation is gone, with its atom');
  }

  console.log('▶ Work for someone else');
  let v1;
  {
    const w = (await work(alice, 'approved')).filter((v) => v.causer === aliceId);
    v1 = w[0]?.id;
    assert(w.length === 1 && same(place(w[0]), { actors: [], roles: APPROVERS }),
      `the request awaits approval and lies with the roles that maintain the rule (got ${show(w)})`);
    assert(!(await alice.signals()).some((m) => m.includes('awaits approval')), 'Alice, who cannot approve, does not see that work');
    for (const { name, user } of [{ name: 'Bob', user: bob }, { name: 'Carol', user: carol }]) {
      const messages = await user.signals();
      assert(messages.some((m) => m.includes(r1)) && messages.some((m) => m.includes('r0')),
        `${name}, an approver, sees what lies with the role (got ${show(messages)})`);
    }
    assert(same(requestsOf(await bob.rows('Basket')), ['r0', r1].sort(byText)), 'the interface on what lies with the role shows both requests');
  }

  console.log('▶ Taking work and passing it on');
  {
    const taken = await bob.patch(`resource/SESSION/1/Basket/${v1}`, [{ op: 'replace', path: 'Take', value: true }]);
    assert(committed(taken), `Bob takes the request (got ${why(taken)})`);
    let v = (await work(bob, 'approved')).find((x) => x.id === v1);
    assert(same(place(v), { actors: [bobId], roles: [] }) && v?.taken === false,
      `it lies with Bob only, with no role, and is no longer marked as taken (got ${show(v)})`);
    assert(same(requestsOf(await bob.rows('MyApprovals')), [r1]), 'Bob finds it among his own work');
    assert(same(requestsOf(await carol.rows('Basket')), ['r0']), 'and it has left the role');
    assert((await bob.signals()).some((m) => m.includes(r1)), 'Bob sees it');
    const carolSees = await carol.signals();
    assert(!carolSees.some((m) => m.includes(r1)) && carolSees.some((m) => m.includes('r0')),
      `Carol no longer does, and still sees the other request (got ${show(carolSees)})`);

    const drawn = await carol.patch(`resource/SESSION/1/Me/${carolId}`, [{ op: 'add', path: 'Draws_32_from', value: bobId }]);
    assert(committed(drawn), `Carol stands in for Bob (got ${why(drawn)})`);
    assert((await carol.signals()).some((m) => m.includes(r1)), 'and sees what lies with Bob, which has not moved');
    assert(same(requestsOf(await bob.rows('MyApprovals')), [r1]), 'it still lies with Bob');
    await carol.patch(`resource/SESSION/1/Me/${carolId}`, [{ op: 'remove', path: `Draws_32_from/${bobId}` }]);
    assert(!(await carol.signals()).some((m) => m.includes(r1)), 'until she no longer stands in');

    const given = await bob.patch(`resource/SESSION/1/MyApprovals/${v1}`, [
      { op: 'add', path: 'Give_32_to', value: carolId }, { op: 'remove', path: `Give_32_to/${bobId}` }]);
    assert(committed(given), `Bob gives it to Carol (got ${why(given)})`);
    assert(same(requestsOf(await carol.rows('MyApprovals')), [r1]), 'it lies with Carol');
    assert(same(requestsOf(await bob.rows('MyApprovals')), []), 'and no longer with Bob');

    const refused = await carol.patch(`resource/SESSION/1/MyApprovals/${v1}`, [{ op: 'add', path: 'Give_32_to', value: aliceId }]);
    assert(refused.body?.isCommitted === false, 'Carol cannot give it to Alice, who is not an approver');
    v = (await work(carol, 'approved')).find((x) => x.id === v1);
    assert(same(place(v), { actors: [carolId], roles: [] }), `so it stays with Carol (got ${show(v)})`);

    const shared = await carol.patch(`resource/SESSION/1/MyApprovals/${v1}`, [
      { op: 'add', path: 'Give_32_to', value: bobId }, { op: 'add', path: 'Give_32_to', value: samId }]);
    v = (await work(carol, 'approved')).find((x) => x.id === v1);
    assert(committed(shared) && same(place(v), { actors: [bobId, carolId, samId].sort(byText), roles: [] }),
      `a violation may lie with several actors at once (got ${show(v)})`);
    const mine = await bob.patch(`resource/SESSION/1/MyApprovals/${v1}`, [{ op: 'replace', path: 'Take', value: true }]);
    v = (await work(bob, 'approved')).find((x) => x.id === v1);
    assert(committed(mine) && same(place(v), { actors: [bobId], roles: [] }),
      `and a user who takes it removes all other actors in one repair (got ${show(v)}, ${why(mine)})`);

    const back = await bob.patch(`resource/SESSION/1/MyApprovals/${v1}`, [{ op: 'remove', path: `Give_32_to/${bobId}` }]);
    v = (await work(bob, 'approved')).find((x) => x.id === v1);
    assert(committed(back) && same(place(v), { actors: [], roles: APPROVERS }),
      `Bob gives it back: a violation that lies with nobody lies with the roles of its rule again (got ${show(v)}, ${why(back)})`);
    assert(same(requestsOf(await carol.rows('Basket')), ['r0', r1].sort(byText)), 'where Carol sees it again');

    await bob.patch(`resource/SESSION/1/Basket/${v1}`, [{ op: 'replace', path: 'Take', value: true }]);
    const toRole = await bob.patch(`resource/SESSION/1/MyApprovals/${v1}`, [
      { op: 'add', path: 'Roles', value: 'Approver' }, { op: 'remove', path: `Give_32_to/${bobId}` }]);
    v = (await work(bob, 'approved')).find((x) => x.id === v1);
    assert(committed(toRole) && same(place(v), { actors: [], roles: ['Approver'] }),
      `a user can also give work to one role through an interface on liesWith[Violation*PrototypeContext.Role] (got ${show(v)}, ${why(toRole)})`);
    assert(same(requestsOf(await carol.rows('Basket')), ['r0', r1].sort(byText)), 'where an approver sees it');
  }

  console.log('▶ Roles that have the work of a rule without a statement of their own');
  {
    // Auditor is in no FOR of an interface, so the spec derives the atom of Ann as the application does.
    const ann = proxied('ann', 'Auditor', 'Ann');
    const annId = createHash('sha256').update('ann').digest('hex').slice(0, 32);
    assert((await ann.signals()).some((m) => m.includes('r0')), 'a role that only maintains a rule, and that no interface names, has its violations');
    const v0 = (await work(bob, 'approved')).find((v) => v.causer === null)?.id;
    await bob.patch(`resource/SESSION/1/Basket/${v0}`, [{ op: 'replace', path: 'Take', value: true }]);
    const toAnn = await bob.patch(`resource/SESSION/1/MyApprovals/${v0}`, [
      { op: 'add', path: 'Give_32_to', value: annId }, { op: 'remove', path: `Give_32_to/${bobId}` }]);
    assert(committed(toAnn), `such a user is an actor who may have the work (got ${why(toAnn)})`);
    assert((await ann.signals()).some((m) => m.includes('r0')) && !(await carol.signals()).some((m) => m.includes('r0')),
      'and then sees it where an approver no longer does');
    await proxied('ann', 'Employee', 'Ann').signals();
    let v = (await work(bob, 'approved')).find((x) => x.id === v0);
    assert(same(place(v), { actors: [], roles: APPROVERS }),
      `until the user comes back without the role: the work leaves that user and lies with the roles (got ${show(v)})`);

    assert((await sam.signals()).some((m) => m.includes('r0')), 'a role that is ISA a role that maintains the rule has its violations');
    const taken = await sam.patch(`resource/SESSION/1/Basket/${v0}`, [{ op: 'replace', path: 'Take', value: true }]);
    assert(committed(taken), `and may take them (got ${why(taken)})`);
    v = (await work(sam, 'approved')).find((x) => x.id === v0);
    assert(same(place(v), { actors: [samId], roles: [] }), `which then lie with that user (got ${show(v)})`);
    await sam.patch(`resource/SESSION/1/MyApprovals/${v0}`, [{ op: 'remove', path: `Give_32_to/${samId}` }]);
  }

  console.log('▶ Resolving work');
  {
    const approvedIt = await carol.patch(`resource/SESSION/1/Approve/${r1}`, [{ op: 'replace', path: 'Approved', value: true }]);
    assert(committed(approvedIt), 'Carol approves the request');
    const row = (await carol.rows('Approve')).find((r) => r._id_ === r1);
    assert(row?.Approved_32_by?._id_ === carolId, `the application records that Carol approved it (got ${show(row?.Approved_32_by)})`);
    assert(!(await work(carol, 'approved')).some((v) => v.id === v1), 'and the violation is gone, with its atom');
    assert(!(await bob.signals()).some((m) => m.includes(r1)), 'for Bob as well');

    const withdrawn = await carol.patch(`resource/SESSION/1/Approve/${r1}`, [{ op: 'replace', path: 'Approved', value: false }]);
    assert(committed(withdrawn), 'Carol withdraws her approval');
    const after = (await carol.rows('Approve')).find((r) => r._id_ === r1);
    assert(after?.Approved_32_by == null, 'the application forgets who approved it');
    const w = (await work(carol, 'approved')).filter((v) => v.causer === carolId);
    assert(w.length === 1 && same(place(w[0]), { actors: [], roles: APPROVERS }),
      `and the new violation lies with the roles of the rule, though Carol caused it and may resolve it (got ${show(w)})`);

    // The ExecEngine removes the approval that the request gives, so the violation is resolved and returns within one transaction.
    const before = w[0]?.id;
    const both = await carol.patch(`resource/SESSION/1/Approve/${r1}`, [
      { op: 'replace', path: 'Approved', value: true }, { op: 'replace', path: 'Withdraw', value: true }]);
    const again = (await work(carol, 'approved')).filter((v) => v.causer === carolId);
    assert(committed(both) && again.length === 1 && same(requestsOf(await carol.rows('Basket')).filter((r) => r === r1), [r1]),
      `a violation that is resolved and returns within one transaction is one violation again (got ${show(again)}, ${why(both)})`);
    console.log(`  (the violation ${again[0]?.id === before ? 'kept its atom' : 'got a new atom with the same SRC and TGT'})`);
  }

  console.log('▶ A user who loses the role');
  {
    const v = (await work(carol, 'approved')).find((x) => x.causer === carolId);
    const taken = await carol.patch(`resource/SESSION/1/Basket/${v?.id}`, [{ op: 'replace', path: 'Take', value: true }]);
    assert(committed(taken), `Carol takes the request (got ${why(taken)})`);
    carol.headers['X-Auth-Request-Groups'] = 'Employee';
    await carol.get('app/navbar');
    const w = (await work(alice, 'approved')).find((x) => x.id === v?.id);
    assert(same(place(w), { actors: [], roles: APPROVERS }),
      `her work leaves her and lies with the roles (got ${show(w)})`);
    assert((await bob.signals()).some((m) => m.includes(r1)), 'where Bob sees it');
    carol.headers['X-Auth-Request-Groups'] = 'Approver';
  }

  console.log('▶ A user with two roles');
  {
    const dave = proxied('dave', 'Employee,Approver', 'Dave');
    const daveId = await dave.actor();
    const made = await dave.post('resource/SESSION/1/NewRequest');
    const r2 = made.body?.content?._id_;
    await dave.patch(`resource/SESSION/1/NewRequest/${r2}`, [{ op: 'replace', path: 'Amount', value: 5 }]);
    const w = (await work(dave, 'approved')).filter((v) => v.causer === daveId);
    assert(w.length === 1 && same(place(w[0]), { actors: [], roles: APPROVERS }),
      `a request of an employee who is an approver too lies with the roles (got ${show(w)})`);
    assert(!(await dave.signals()).some((m) => m.includes('awaits approval')), 'who does not see it while working as an employee');
    await dave.activate('Approver');
    assert((await dave.signals()).some((m) => m.includes(r2)), 'and sees it while working as an approver');
    const own = await dave.patch(`resource/SESSION/1/Approve/${r2}`, [{ op: 'replace', path: 'Approved', value: true }]);
    assert(own.body?.isCommitted === false, 'an invariant on the recorded actors holds: Dave cannot approve his own request');
  }

  console.log('▶ Work that may not lie with the one who asked for it');
  {
    const ivan = proxied('ivan', 'Employee,Reviewer', 'Ivan');
    const judy = proxied('judy', 'Reviewer', 'Judy');
    const [ivanId, judyId] = [await ivan.actor(), await judy.actor()];
    const made = await ivan.post('resource/SESSION/1/NewRequest');
    const r6 = made.body?.content?._id_;
    const filled = await ivan.patch(`resource/SESSION/1/NewRequest/${r6}`, [{ op: 'replace', path: 'Amount', value: 7 }]);
    assert(made.status < 300 && committed(filled), `a reviewer can make a request (got ${why(made)})`);
    const mine = async () => (await work(ivan, 'reviewed')).filter((v) => v.causer === ivanId);
    const w = await mine();
    assert(w.length === 1 && same(place(w[0]), { actors: [], roles: ['Reviewer'] }),
      `its review lies with the role Reviewer, and not with its causer, without a term after TO (got ${show(w)})`);
    await ivan.activate('Reviewer');
    const own = await ivan.patch(`resource/SESSION/1/ReviewBasket/${w[0]?.id}`, [{ op: 'replace', path: 'Take', value: true }]);
    assert(own.body?.isCommitted === false, 'Ivan cannot take the review of his own request');
    assert(same(place((await mine())[0]), { actors: [], roles: ['Reviewer'] }), 'so it stays with the role');
    const taken = await judy.patch(`resource/SESSION/1/ReviewBasket/${w[0]?.id}`, [{ op: 'replace', path: 'Take', value: true }]);
    assert(committed(taken) && same(place((await mine())[0]), { actors: [judyId], roles: [] }),
      `and Judy can (got ${show(await mine())}, ${why(taken)})`);
  }

  console.log('▶ Work with a place of its own');
  {
    const frank = proxied('frank', 'Checker', 'Frank');
    const heidi = proxied('heidi', 'Checker', 'Heidi');
    const [frankId, heidiId] = [await frank.actor(), await heidi.actor()];
    const region = async () => (await frank.post('resource/SESSION/1/Regions')).body?.content?._id_;
    const [north, south, west] = [await region(), await region(), await region()];
    const set = await frank.patch(`resource/SESSION/1/Regions/${north}`, [{ op: 'replace', path: 'Checker', value: frankId }]);
    assert(committed(set), `Frank checks the requests of the North (got ${why(set)})`);
    const basket = await frank.patch(`resource/SESSION/1/Regions/${south}`, [{ op: 'replace', path: 'Basket', value: 'Checkers South' }]);
    assert(committed(basket), `the South has a basket that the script declares (got ${why(basket)})`);

    const requestIn = async (reg) => {
      const id = (await alice.post('resource/SESSION/1/NewRequest')).body?.content?._id_;
      await alice.patch(`resource/SESSION/1/NewRequest/${id}`, [
        { op: 'replace', path: 'Amount', value: 1 }, { op: 'replace', path: 'Region', value: reg }]);
      return id;
    };
    const [r3, r4, r5] = [await requestIn(north), await requestIn(south), await requestIn(west)];

    const w = await work(alice, 'checked');
    const places = w.map((v) => `${v.actors.join(',')}|${v.roles.join(',')}`).sort(byText);
    assert(w.length === 3 && same(places, [`${frankId}|`, 'Checkers South|', '|Checker'].sort(byText)),
      `the term after TO places a request with the checker of its region, else with the basket of its region, else it lies with the role (got ${show(w)})`);
    const sees = async (user) => {
      const messages = await user.signals();
      return [r3, r4, r5].map((r) => messages.some((m) => m.includes(r)));
    };
    assert(same(await sees(frank), [true, false, true]),
      `Frank sees his own work and what lies with the role, not the basket of the South (got ${show(await sees(frank))})`);
    assert(same(await sees(heidi), [false, false, true]),
      `Heidi, a checker too, sees only what lies with the role (got ${show(await sees(heidi))})`);
    const member = await heidi.patch(`resource/SESSION/1/Me/${heidiId}`, [{ op: 'add', path: 'Draws_32_from', value: 'Checkers South' }]);
    assert(committed(member), 'Heidi draws from the basket of the South');
    assert(same(await sees(heidi), [false, true, true]),
      `and sees what lies in it, and still not the work of Frank (got ${show(await sees(heidi))})`);
  }

  console.log('▶ A visitor with a bearer token');
  {
    const grace = browser({ Authorization: `Bearer ${token({ sub: 'grace-0042', scp: ['Approver'], preferred_username: 'Grace' })}` });
    const me = await grace.rows('Me');
    assert(me.length === 1 && me[0]?.Name === 'Grace',
      `has an actor whose name is a claim of the token (got ${show(me.map((m) => m.Name))})`);
    assert((await grace.signals()).some((m) => m.includes('r0')), 'and sees the basket of her role');

    // A token is the word of the identity service, so headers that say something else do not count.
    const disguised = browser({
      Authorization: `Bearer ${token({ sub: 'grace-0042', scp: ['Approver'], preferred_username: 'Grace' })}`,
      'X-Auth-Request-User': 'bob',
      'X-Auth-Request-Preferred-Username': 'Bob',
      'X-Auth-Request-Email': 'bob@example.org',
    });
    const who = await disguised.rows('Me');
    assert(who[0]?._id_ === me[0]?._id_ && who[0]?._id_ !== bobId && who[0]?.Name === 'Grace' && who[0]?.Email == null,
      `a token wins over the headers of a proxy: the actor and the claims are those of the token (got ${show([who[0]?._id_ === me[0]?._id_, who[0]?.Name, who[0]?.Email])})`);
  }

  console.log('▶ Concurrent requests of one script with a token and no cookie (prototype#600)');
  {
    // A script sends no cookie, so every request starts a session of its own, and all requests of
    // one client have the same actor. Until v3.3.3 the ENFORCE that allows Anonymous to every
    // session read all rows of SESSION with shared locks, while each request held a lock on its own
    // new session, so concurrent requests deadlocked (MySQL error 1213).
    const auth = { Authorization: `Bearer ${token({ sub: 'grace-0042', scp: ['Approver'], preferred_username: 'Grace' })}` };
    const statuses = [];
    for (let round = 0; round < 4; round++) {
      const batch = await Promise.all(Array.from({ length: 12 }, async () => {
        const resp = await fetch(`${baseUrl}/api/v1/resource/SESSION/1/Me`, { headers: auth });
        const text = await resp.text();
        if (resp.status === 200) return 200;
        // The kind of failure: the status, the error and the start of the statement that failed
        const m = text.replace(/\s+/g, ' ').match(/MYSQL err(\d+).*?in query: (.{0,60})/);
        return m ? `${resp.status} err${m[1]} ${m[2]}` : `${resp.status} ${text.replace(/\s+/g, ' ').slice(0, 120)}`;
      }));
      statuses.push(...batch);
    }
    const failed = statuses.filter((s) => s !== 200);
    const kinds = {};
    for (const f of failed) kinds[f] = (kinds[f] ?? 0) + 1;
    assert(failed.length === 0,
      `48 concurrent requests without a cookie all succeed (got ${failed.length} failures: ${show(kinds)})`);
  }
} finally {
  identityService.close();
}

const failures = failureCount();
console.log(failures === 0 ? '\nAll actor checks passed' : `\n${failures} actor check(s) failed`);
process.exit(failures === 0 ? 0 : 1);
