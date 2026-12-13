/**
 * Regression test for actors and work baskets (Ampersand#1802, OK-41 and OK-42).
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

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const show = (x) => JSON.stringify(x);

/** Every violation atom with the request it is about, where it lies and who caused it. */
async function work(user, rule) {
  const out = [];
  for (const row of await user.rows('AllWork')) {
    if (!row._id_.startsWith(`VIOLATION.${rule}_`)) continue;
    out.push({ id: row._id_, liesWith: row.Lies_32_with?._id_ ?? null, causer: row.Causer?._id_ ?? null });
  }
  return out;
}

/** The requests in the rows of an interface whose rows are violations. */
const requestsOf = (rows) => rows.map((row) => row.Request?._id_).sort();

try {
  const alice = proxied('alice', 'Employee', 'Alice');
  const erin = proxied('erin', 'Employee', 'Erin');
  const bob = proxied('bob', 'Approver', 'Bob');
  const carol = proxied('carol', 'Approver', 'Carol');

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
  const [aliceId, bobId, carolId] = [await alice.actor(), await bob.actor(), await carol.actor()];

  console.log('▶ Work from the initial population');
  {
    const w = await work(alice, 'approved');
    assert(w.length === 1 && w[0].liesWith === 'approved' && w[0].causer === null,
      `the request of the initial population lies in the basket of the rule and has no causer (got ${show(w)})`);
  }

  console.log('▶ Your own work');
  const created = await alice.post('resource/SESSION/1/NewRequest');
  const r1 = created.body?.content?._id_;
  {
    assert(created.body?.isCommitted === true && typeof r1 === 'string', `Alice makes a request (got ${created.status})`);
    const row = (await alice.rows('NewRequest')).find((r) => r._id_ === r1);
    assert(row?.Requested_32_by?._id_ === aliceId, `the application records that Alice made it (got ${show(row?.Requested_32_by)})`);

    const w = await work(alice, 'hasAmount');
    assert(w.length === 1 && w[0].liesWith === aliceId && w[0].causer === aliceId,
      `the request without an amount lies with Alice, who caused it (got ${show(w)})`);
    assert((await alice.signals()).some((m) => m.includes(r1) && m.includes('no amount')), 'Alice sees it');
    assert(!(await erin.signals()).some((m) => m.includes(r1)), 'her colleague Erin, with the same role, does not');
    assert(!(await bob.signals()).some((m) => m.includes('no amount')), 'and an approver does not either');

    const patched = await alice.patch(`resource/SESSION/1/NewRequest/${r1}`, [{ op: 'replace', path: 'Amount', value: 25 }]);
    assert(patched.body?.isCommitted === true, 'Alice fills in the amount');
    assert(same(await work(alice, 'hasAmount'), []), 'and the violation is gone, with its atom');
  }

  console.log('▶ Work for someone else: the basket');
  let v1;
  {
    const w = (await work(alice, 'approved')).filter((v) => v.causer === aliceId);
    v1 = w[0]?.id;
    assert(w.length === 1 && w[0].liesWith === 'approved',
      `the request awaits approval in the basket, because Alice cannot approve (got ${show(w)})`);
    assert(!(await alice.signals()).some((m) => m.includes('awaits approval')), 'Alice does not see that work');
    for (const [name, user] of [['Bob', bob], ['Carol', carol]]) {
      const messages = await user.signals();
      assert(messages.some((m) => m.includes(r1)) && messages.some((m) => m.includes('r0')),
        `${name}, an approver, sees what lies in the basket (got ${show(messages)})`);
    }
    assert(same(requestsOf(await bob.rows('Basket')), ['r0', r1].sort()), 'the interface on the basket shows both requests');
  }

  console.log('▶ Taking work and passing it on');
  {
    const taken = await bob.patch(`resource/SESSION/1/Basket/${v1}`, [{ op: 'replace', path: 'Take', value: true }]);
    assert(taken.body?.isCommitted === true, `Bob takes the request (got ${show(taken.body?.notifications?.invariants ?? taken.text.slice(0, 200))})`);
    assert(same(requestsOf(await bob.rows('MyApprovals')), [r1]), 'it lies with Bob');
    assert(same(requestsOf(await carol.rows('Basket')), ['r0']), 'and has left the basket');
    assert((await bob.signals()).some((m) => m.includes(r1)), 'Bob sees it');
    const carolSees = await carol.signals();
    assert(!carolSees.some((m) => m.includes(r1)) && carolSees.some((m) => m.includes('r0')),
      `Carol no longer does, and still sees the other request (got ${show(carolSees)})`);

    const drawn = await carol.patch(`resource/SESSION/1/Me/${carolId}`, [{ op: 'add', path: 'Draws_32_from', value: bobId }]);
    assert(drawn.body?.isCommitted === true, `Carol stands in for Bob (got ${show(drawn.body?.notifications?.invariants ?? drawn.text.slice(0, 200))})`);
    assert((await carol.signals()).some((m) => m.includes(r1)), 'and sees what lies with Bob, which has not moved');
    assert(same(requestsOf(await bob.rows('MyApprovals')), [r1]), 'it still lies with Bob');
    await carol.patch(`resource/SESSION/1/Me/${carolId}`, [{ op: 'remove', path: `Draws_32_from/${bobId}` }]);
    assert(!(await carol.signals()).some((m) => m.includes(r1)), 'until she no longer stands in');

    const given = await bob.patch(`resource/SESSION/1/MyApprovals/${v1}`, [{ op: 'replace', path: 'Give_32_to', value: carolId }]);
    assert(given.body?.isCommitted === true, `Bob gives it to Carol (got ${show(given.body?.notifications?.invariants ?? given.text.slice(0, 200))})`);
    assert(same(requestsOf(await carol.rows('MyApprovals')), [r1]), 'it lies with Carol');
    assert(same(requestsOf(await bob.rows('MyApprovals')), []), 'and no longer with Bob');

    const refused = await carol.patch(`resource/SESSION/1/MyApprovals/${v1}`, [{ op: 'replace', path: 'Give_32_to', value: aliceId }]);
    assert(refused.body?.isCommitted === false, 'Carol cannot give it to Alice, who is not an approver');
    assert(same(requestsOf(await carol.rows('MyApprovals')), [r1]), 'so it stays with Carol');

    const back = await carol.patch(`resource/SESSION/1/MyApprovals/${v1}`, [{ op: 'replace', path: 'Give_32_to', value: 'approved' }]);
    assert(back.body?.isCommitted === true, 'Carol puts it back in the basket');
    assert(same(requestsOf(await bob.rows('Basket')), ['r0', r1].sort()), 'where Bob sees it again');
  }

  console.log('▶ Roles that have the work of a rule without a statement of their own');
  {
    // Auditor is in no FOR of an interface, so the spec derives the atom of Ann as the application does.
    const ann = proxied('ann', 'Auditor', 'Ann');
    const annId = createHash('sha256').update('ann').digest('hex').slice(0, 32);
    assert((await ann.signals()).some((m) => m.includes('r0')), 'a role that only maintains a rule, and that no interface names, sees the basket of that rule');
    const v0 = (await work(bob, 'approved')).find((v) => v.causer === null && v.liesWith === 'approved');
    const toAnn = await bob.patch(`resource/SESSION/1/Basket/${v0?.id}`, [{ op: 'replace', path: 'Give_32_to', value: annId }]);
    assert(toAnn.body?.isCommitted === true, `such a user is an actor who may have the work (got ${show(toAnn.body?.notifications?.invariants ?? toAnn.text.slice(0, 200))})`);
    assert((await ann.signals()).some((m) => m.includes('r0')) && !(await carol.signals()).some((m) => m.includes('r0')),
      'and then sees it where an approver no longer does');
    await proxied('ann', 'Employee', 'Ann').signals();
    assert((await work(bob, 'approved')).find((v) => v.id === v0?.id)?.liesWith === 'approved',
      'until the user comes back without the role, and the work is in the basket again');

    const sam = proxied('sam', 'Senior', 'Sam');
    const samId = await sam.actor();
    assert((await sam.signals()).some((m) => m.includes(r1)), 'a role that is ISA a role that maintains the rule sees its basket');
    const taken = await sam.patch(`resource/SESSION/1/Basket/${v1}`, [{ op: 'replace', path: 'Take', value: true }]);
    assert(taken.body?.isCommitted === true, `and may have its work (got ${show(taken.body?.notifications?.invariants ?? taken.text.slice(0, 200))})`);
    const w = (await work(sam, 'approved')).filter((v) => v.id === v1);
    assert(w[0]?.liesWith === samId, `which then lies with that user (got ${show(w)})`);
    await sam.patch(`resource/SESSION/1/MyApprovals/${v1}`, [{ op: 'replace', path: 'Give_32_to', value: 'approved' }]);
  }

  console.log('▶ Resolving work');
  {
    const approvedIt = await carol.patch(`resource/SESSION/1/Approve/${r1}`, [{ op: 'replace', path: 'Approved', value: true }]);
    assert(approvedIt.body?.isCommitted === true, 'Carol approves the request');
    const row = (await carol.rows('Approve')).find((r) => r._id_ === r1);
    assert(row?.Approved_32_by?._id_ === carolId, `the application records that Carol approved it (got ${show(row?.Approved_32_by)})`);
    assert(!(await work(carol, 'approved')).some((v) => v.id === v1), 'and the violation is gone, with its atom');
    assert(!(await bob.signals()).some((m) => m.includes(r1)), 'for Bob as well');

    const withdrawn = await carol.patch(`resource/SESSION/1/Approve/${r1}`, [{ op: 'replace', path: 'Approved', value: false }]);
    assert(withdrawn.body?.isCommitted === true, 'Carol withdraws her approval');
    const after = (await carol.rows('Approve')).find((r) => r._id_ === r1);
    assert(after?.Approved_32_by == null, 'the application forgets who approved it');
    const w = (await work(carol, 'approved')).filter((v) => v.causer === carolId);
    assert(w.length === 1 && w[0].liesWith === carolId,
      `and the new violation lies with Carol, who caused it and may resolve it (got ${show(w)})`);
  }

  console.log('▶ A user who loses the role');
  {
    carol.headers['X-Auth-Request-Groups'] = 'Employee';
    await carol.get('app/navbar');
    const w = (await work(alice, 'approved')).filter((v) => v.causer === carolId);
    assert(w.length === 1 && w[0].liesWith === 'approved',
      `her work goes back to the basket (got ${show(w)})`);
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
    assert(w.length === 1 && w[0].liesWith === daveId,
      `a request of an employee who is an approver too lies with that user (got ${show(w)})`);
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
    assert(made.status < 300 && filled.body?.isCommitted === true,
      `a reviewer can make a request (got ${show(made.body?.notifications?.invariants ?? made.text.slice(0, 200))})`);
    const mine = async () => (await work(ivan, 'reviewed')).filter((v) => v.causer === ivanId);
    const w = await mine();
    assert(w.length === 1 && w[0].liesWith === 'reviewed',
      `its review lies in the basket of the rule, where the term after TO sends it, and not with its causer (got ${show(w)})`);
    await ivan.activate('Reviewer');
    const own = await ivan.patch(`resource/SESSION/1/ReviewBasket/${w[0].id}`, [{ op: 'replace', path: 'Take', value: true }]);
    assert(own.body?.isCommitted === false, 'Ivan cannot take the review of his own request');
    assert((await mine())[0]?.liesWith === 'reviewed', 'so it stays in the basket');
    const taken = await judy.patch(`resource/SESSION/1/ReviewBasket/${w[0].id}`, [{ op: 'replace', path: 'Take', value: true }]);
    assert(taken.body?.isCommitted === true && (await mine())[0]?.liesWith === judyId,
      `and Judy can (got ${show(taken.body?.notifications?.invariants ?? taken.text.slice(0, 200))})`);
  }

  console.log('▶ Work with a place of its own');
  {
    const frank = proxied('frank', 'Checker', 'Frank');
    const heidi = proxied('heidi', 'Checker', 'Heidi');
    const [frankId, heidiId] = [await frank.actor(), await heidi.actor()];
    const region = async () => (await frank.post('resource/SESSION/1/Regions')).body?.content?._id_;
    const [north, south, west] = [await region(), await region(), await region()];
    const set = await frank.patch(`resource/SESSION/1/Regions/${north}`, [{ op: 'replace', path: 'Checker', value: frankId }]);
    assert(set.body?.isCommitted === true, `Frank checks the requests of the North (got ${show(set.body?.notifications?.invariants ?? set.text.slice(0, 200))})`);
    const basket = await frank.patch(`resource/SESSION/1/Regions/${south}`, [{ op: 'replace', path: 'Basket', value: 'Checkers South' }]);
    assert(basket.body?.isCommitted === true, `the South has a basket that the script declares (got ${show(basket.body?.notifications?.invariants ?? basket.text.slice(0, 200))})`);

    const requestIn = async (reg) => {
      const id = (await alice.post('resource/SESSION/1/NewRequest')).body?.content?._id_;
      await alice.patch(`resource/SESSION/1/NewRequest/${id}`, [
        { op: 'replace', path: 'Amount', value: 1 }, { op: 'replace', path: 'Region', value: reg }]);
      return id;
    };
    const [r3, r4, r5] = [await requestIn(north), await requestIn(south), await requestIn(west)];

    const w = await work(alice, 'checked');
    assert(w.length === 3 && same(w.map((v) => v.liesWith).sort(), [frankId, 'Checkers South', 'checked'].sort()),
      `a request lies with the checker of its region, else in the basket of its region, else in the basket of the rule (got ${show(w)})`);
    const sees = async (user) => {
      const messages = await user.signals();
      return [r3, r4, r5].map((r) => messages.some((m) => m.includes(r)));
    };
    assert(same(await sees(frank), [true, false, true]),
      `Frank sees his own work and the basket of the rule, not the basket of the South (got ${show(await sees(frank))})`);
    assert(same(await sees(heidi), [false, false, true]),
      `Heidi, a checker too, sees only the basket of the rule (got ${show(await sees(heidi))})`);
    const member = await heidi.patch(`resource/SESSION/1/Me/${heidiId}`, [{ op: 'add', path: 'Draws_32_from', value: 'Checkers South' }]);
    assert(member.body?.isCommitted === true, 'Heidi draws from the basket of the South');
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
