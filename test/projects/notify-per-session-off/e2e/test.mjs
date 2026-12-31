/**
 * Regression test for who gets the signal of a violation, with the door off (prototype#639, Ampersand 7.2.0).
 *
 * Run: test/run-regression.sh notify-per-session-off
 *
 * The model of test/projects/notify-per-session. Without the door no session has an actor, and every session may
 * activate every role; a session gets only the signals of what arose in it, whichever role is active.
 */
import { assert, failureCount } from '../../../spec-support/browser-spec.mjs';
import { session, violationsOf } from '../../notify-per-session/support.mjs';

const show = (x) => JSON.stringify(x);
const same = (got, want) => show(got) === show(want);

const anon1 = session();
const anon2 = session();
const r1 = await anon1.newRequest();
assert(r1.committed, `a session makes a request without an amount (got ${show(r1)})`);
assert(same(await anon1.about(r1.id), ['hasAmount']), `it gets the signal of the violation it caused (got ${show(await anon1.about(r1.id))})`);
for (const role of ['Employee', 'Anonymous', 'Visitor']) {
  const status = await anon2.activate(role);
  assert(status === 200 && same(await anon2.about(r1.id), []), `another session with ${role} active does not get it (HTTP ${status}, got ${show(await anon2.about(r1.id))})`);
}
assert(same(await anon1.about(r1.id), ['hasAmount']), 'the first session still gets it');
const v1 = await violationsOf(anon1, r1.id);
assert(v1.Missing.exists && v1.Missing.aroseInSession === true, `the violation records the session it arose in (got ${show(v1)})`);

process.exit(failureCount() > 0 ? 1 : 0);
