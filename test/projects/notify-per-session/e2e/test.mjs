/**
 * Regression test for who gets the signal of a violation, with the door on (prototype#639, Ampersand 7.2.0).
 *
 * Run: test/run-regression.sh notify-per-session
 *
 * hasAmount lies with the roles Employee and Anonymous; approved lies with the owner of a request, and no role
 * maintains it. A session without an actor gets only the signals of what arose in it; a session with an actor gets
 * the work of its active role and what lies with its actor; nobody gets a signal merely for having caused it.
 */
import { assert, failureCount } from '../../../spec-support/browser-spec.mjs';
import { actorId, expireSessionOf, session, violationsOf } from '../support.mjs';

const show = (x) => JSON.stringify(x);
const same = (got, want) => show(got) === show(want);

const anon1 = session();
const anon2 = session();
const erin = session('erin', 'Employee');
const bob = session('bob', 'Employee');
const vic = session('vic', 'Visitor');

console.log('▶ Sessions without an actor');
assert(same(await anon2.roles(), ['Anonymous*']), `an anonymous session has the active role Anonymous (got ${show(await anon2.roles())})`);
const r1 = await anon1.newRequest();
assert(r1.committed, `an anonymous session makes a request without an amount (got ${show(r1)})`);
assert(same(await anon1.about(r1.id), ['hasAmount']), `it gets the signal of the violation it caused (got ${show(await anon1.about(r1.id))})`);
assert(same(await anon2.about(r1.id), []), `another anonymous session does not, although its active role maintains hasAmount (got ${show(await anon2.about(r1.id))})`);
const v1 = await violationsOf(erin, r1.id);
assert(v1.Missing.exists && v1.Missing.aroseInSession === true, `the violation records the session it arose in (got ${show(v1)})`);

console.log('▶ Sessions with an actor');
assert(same(await erin.about(r1.id), ['hasAmount']), `an Employee gets the work of its role, also when an anonymous session caused it (got ${show(await erin.about(r1.id))})`);
const r2 = await vic.newRequest(actorId('erin'));
assert(r2.committed, `a Visitor makes a request owned by erin without an amount (got ${show(r2)})`);
const v2 = await violationsOf(erin, r2.id);
assert(v2.Missing.exists && v2.Pending.exists, `both violations of that request exist (got ${show(v2)})`);
assert(v2.Missing.aroseInSession === false && v2.Pending.aroseInSession === false, `and neither records the session of the Visitor, who has an actor (got ${show(v2)})`);
assert(same(await vic.about(r2.id), []), `the Visitor, who caused them, gets no signal of them (got ${show(await vic.about(r2.id))})`);
assert(same(await erin.about(r2.id), ['approved', 'hasAmount']), `erin gets approved by her actor and hasAmount by her role (got ${show(await erin.about(r2.id))})`);
assert(same(await bob.about(r2.id), ['hasAmount']), `bob, another Employee, gets only hasAmount (got ${show(await bob.about(r2.id))})`);
const r3 = await erin.newRequest(actorId('bob'));
assert(r3.committed, `erin makes a request owned by bob (got ${show(r3)})`);
assert(same(await erin.about(r3.id), ['hasAmount']), `erin gets hasAmount by her role, not approved, which lies with bob (got ${show(await erin.about(r3.id))})`);
assert(same(await bob.about(r3.id), ['approved', 'hasAmount']), `bob gets both (got ${show(await bob.about(r3.id))})`);
assert(same(await anon2.about(r2.id), []) && same(await anon2.about(r3.id), []), 'an anonymous session gets no signal of what sessions with an actor caused');

console.log('▶ The end of a session without an actor');
{
  // An expired session that comes back: the framework resets it, so it continues as a new session
  const anon5 = session();
  const r5 = await anon5.newRequest();
  assert(same(await anon5.about(r5.id), ['hasAmount']), `a session gets the signal of what it caused (got ${show(await anon5.about(r5.id))})`);
  await expireSessionOf(erin, r5.id);
  await anon5.api('app/notifications'); // meets the expired session, which the framework resets
  const after5 = await violationsOf(erin, r5.id);
  assert(after5.Missing.exists && after5.Missing.aroseInSession === false, `after the reset the violation exists and records no session (got ${show(after5)})`);
  assert(same(await anon5.about(r5.id), []), `and the reset session no longer gets its signal (got ${show(await anon5.about(r5.id))})`);

  // An expired session that does not come back: the next new session collects it as garbage
  const anon3 = session();
  const r4 = await anon3.newRequest();
  await expireSessionOf(erin, r4.id);
  await session().api('app/navbar'); // a new session starts, which deletes the expired sessions
  const after4 = await violationsOf(erin, r4.id);
  assert(after4.Missing.exists && after4.Missing.aroseInSession === false, `after the garbage collection the violation exists and records no session (got ${show(after4)})`);
}

console.log('▶ A session without an actor that gets one');
{
  const anon6 = session();
  const r6 = await anon6.newRequest();
  assert(same(await anon6.about(r6.id), ['hasAmount']), `an anonymous session gets the signal of what it caused (got ${show(await anon6.about(r6.id))})`);
  anon6.headers['X-Auth-Request-User'] = 'vera';
  anon6.headers['X-Auth-Request-Groups'] = 'Visitor';
  assert((await anon6.rows('Me'))[0]?._id_ === actorId('vera'), 'the same session, behind the door as vera (Visitor), has her actor');
  const after6 = await violationsOf(erin, r6.id);
  assert(after6.Missing.exists && after6.Missing.aroseInSession === true, `the violation still records the session it arose in (got ${show(after6)})`);
  assert(same(await anon6.about(r6.id), []), `but the session, which now has an actor, no longer gets its signal (got ${show(await anon6.about(r6.id))})`);
}

process.exit(failureCount() > 0 ? 1 : 0);
