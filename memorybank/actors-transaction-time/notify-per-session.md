# The proof notify-per-session: who sees a violation, and what it costs

This note answers two questions about a proof for prototype#639: does every session see exactly the violations meant for it,
and what does it cost when every process rule with a violation type is evaluated for every session.
The measurements are of 31 December 2026, on a MacBook with an M-series processor, with the regression stack of this repository
(`test/runtime-stack.compose.yaml`), on the local branch `notify-per-session-proof` from main 760f18c8 (framework v4.1.0).
The branch is not pushed.

## The proof

The compiler of the proof (`notify-per-session-proof:635cb19ec*`, on top of Ampersand v7.1.0) makes the term of a process rule
in a script with actors say which session sees which violation.
The term has three parts: the violation lies with the actor of the session or with an actor the session draws from;
it lies with an active role of the session (`liesWith[Violation*PrototypeContext.Role];sessionActiveRoles~;"_SESSION"`);
or it arose in this session (`aroseIn[Violation*SESSION]`, which `createViolation<R>` fills with `"_SESSION"`) and the session has no actor.
Such a rule has the field `violationType` in `rules.json`, such as `VIOL_approved`.
The term was read from `conjuncts.json` (`show-term.py` in the scratchpad of the measuring session; the longest expression comment holds the whole term).

The framework side of the proof is two changes.
`Rule` reads `violationType`, and `AmpersandApp::setRulesToMaintain` adds every signal rule with a violation type to the rules of every session,
with or without an actor, next to the rules of its active roles.
The compiler v7.1.0 of the comparison (`4121df318`, the same build without the proof) writes no `violationType`,
so the changes do nothing under it, and one state of the code serves both stands.

## Who sees a violation (part B)

1. **An actor gets the signal of a violation that lies with him.**
   In `test/projects/signal-without-role` the visitor Bob makes a request with himself as approver,
   and `app/notifications` of his session gives the signal "A request awaits approval." of that request;
   he does not get the signal of r1, which lies with the actor basket, and Carol, another actor, does not get Bob's.
   The spec asserts this on the branch and passes with the proof; with compiler v7.1.0 Bob got no signal.
   The framework shortens a long atom id in a message ("…5bb...62-8dec…"), so the spec compares on a prefix of the id.
2. **A logged-in user without the role sees nothing that lies with the role.**
   `test/projects/actors` passes with the proof, 82 of 82 checks, among which "Alice, who cannot approve, does not see that work".
   In the probe model (`notify-probe/model/main.adl`, door on, `hasAmount` maintained by Employee) an anonymous session makes a request
   without an amount; erin (Employee) gets its signal, and vic (Visitor, logged in with an actor, a role that maintains nothing) does not.
3. **A session without an actor gets the violation it caused, and only that.**
   With the door on and with the door off, anonymous session 1 gets the signal of its request without an amount,
   and anonymous session 2 does not.
   With `session.expirationTime: 20`, a session that expires ends in two ways: a new session starts and deletes the expired sessions,
   or the expired session comes back and the middleware resets it (`resetSession`).
   In both ways the violation exists afterwards, and its `aroseIn` is empty.
   A session that comes back after the deletion with the same cookie gets a new session atom with the same id, and does not see its violation.
4. **A session that gets an actor no longer sees what it caused.**
   With the door on, anonymous session 1 sends the headers of vera (Visitor) with the same cookie afterwards:
   the session id stays the same, the session gets an actor, `aroseIn` still names that id, and the signal is gone,
   because the third part of the term asks for a session without an actor and Visitor does not maintain the rule.
   After `resetSession` the session has a new id and does not see the violation either;
   that was measured with an expired session, and `AmpersandApp::login`, which a login of SIAM calls, uses the same `resetSession`.
5. **Without the door a session has one active role.**
   A new session gets every role as an allowed role, and one of them is active: Visitor, the last that `initSessionAtom` turns on,
   because `PrototypeContext.sessionActiveRoles` is univalent (`uni: true` in `relations.json`).
   With Visitor active a second session does not get the signal that lies with Employee; after a `PATCH` on `app/roles` that makes Employee active, it does.
   A session without the door has no actor, so it also sees what it caused itself.
6. **The atom in `aroseIn` is the session cookie.**
   The atom of SESSION is the PHP session id (`Session.php:87`, `makeAtom(session_id())`), which is the value of the session cookie.
   A field `"Arose in" : aroseIn` in an interface for Anonymous shows it to another anonymous session, with the door on and off;
   a browser that sets that value as its cookie is session 1 from then on, and gets its signal.
   This is a vulnerability: every field or VIEW on `aroseIn`, or on a term through it, hands out a valid session,
   and the database holds the id with every violation that a session without an actor caused.
   A SESSION atom of its own, apart from the PHP session id, takes that away.

## What it costs (part A)

`gen-scale.py <requests> <plain|halfsignal> <dir> [steps]` writes the script of purchase requests in the language of 7.x.
A request has an amount and a number of approval steps, and every request of the initial population violates every step.
In the variant `plain` the role Approver maintains every step.
In the variant `halfsignal` the role Approver maintains the odd steps, and the even steps have no role but `SIGNAL stepK TO SRC;owner`;
the even requests have the owner bob, the odd ones the owner basket, and a new request has its maker alice as owner.
`measure-scale.sh` times, after three reads per session to warm up, seven new requests, seven amounts and seven approvals,
and 31 reads of `app/notifications` for each of four sessions behind the door:
bob (Approver), alice (Employee), vic (Visitor, a role that maintains nothing) and an anonymous session.
The table gives medians in ms; the spread from the 10th to the 90th percentile was at most a few ms, and is in `notify-per-session-raw.txt`.
Every configuration was measured once, first with v7.1.0 and then with the proof.

| requests | steps | variant | stand | new request | amount | approval | notifications bob | alice | vic | anonymous | signals bob / alice / vic / anon |
| ---: | ---: | --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | --- |
| 500 | 2 | plain | v7.1.0 | 83 | 43 | 58 | 23 | 14 | 13 | 13 | 1007 / 0 / 0 / 0 |
| 500 | 2 | plain | proof | 83 | 41 | 62 | 23 | 15 | 15 | 15 | 1007 / 0 / 0 / 0 |
| 500 | 2 | halfsignal | v7.1.0 | 83 | 40 | 50 | 17 | 13 | 12 | 12 | 500 / 0 / 0 / 0 |
| 500 | 2 | halfsignal | proof | 80 | 42 | 53 | 20 | 14 | 14 | 13 | 750 / 7 / 0 / 0 |
| 2000 | 2 | plain | v7.1.0 | 191 | 90 | 165 | 53 | 16 | 15 | 15 | 4007 / 0 / 0 / 0 |
| 2000 | 2 | plain | proof | 175 | 76 | 142 | 50 | 17 | 17 | 17 | 4007 / 0 / 0 / 0 |
| 2000 | 2 | halfsignal | v7.1.0 | 193 | 87 | 126 | 33 | 16 | 15 | 15 | 2000 / 0 / 0 / 0 |
| 2000 | 2 | halfsignal | proof | 184 | 80 | 135 | 42 | 17 | 17 | 17 | 3000 / 7 / 0 / 0 |
| 100 | 30 | plain | v7.1.0 | 343 | 141 | 178 | 73 | 37 | 37 | 37 | 3203 / 0 / 0 / 0 |
| 100 | 30 | plain | proof | 353 | 144 | 183 | 77 | 50 | 50 | 49 | 3203 / 0 / 0 / 0 |
| 100 | 30 | halfsignal | v7.1.0 | 345 | 130 | 142 | 53 | 35 | 34 | 34 | 1598 / 0 / 0 / 0 |
| 100 | 30 | halfsignal | proof | 352 | 135 | 160 | 69 | 51 | 50 | 48 | 2348 / 105 / 0 / 0 |

The installation, with `ignoreInvariantRules=true`, took 3 to 7 s in both stands at two steps,
and at 100 requests with 30 steps 10.7 s and 9.5 s with v7.1.0 against 18.8 s and 25.3 s with the proof.

## Findings

1. A session that does not get the rules of the steps now pays 1 to 2 ms more per read of its notifications at two steps,
   and 12 to 16 ms more at 30 steps (37 ms became 50 ms).
   That stays below what the approver pays now in every configuration: 15 against 23 ms, 17 against 53 ms, 50 against 73 ms.
2. The approver pays the same in the variant `plain` (23 and 23 ms, 53 and 50 ms, 73 and 77 ms), where he gets the same signals.
   In the variant `halfsignal` he pays more (17 to 20, 33 to 42, 53 to 69 ms) and gets more signals,
   because with the proof the violations of the SIGNAL steps of his own requests reach him (750 against 500, 3000 against 2000, 2348 against 1598).
   The claim "the approver pays not noticeably more" holds where he gets the same work, and the extra cost elsewhere is the cost of the work that the proof delivers.
3. The transactions differ within a few ms between the stands, in both directions; the proof adds no measurable cost to them.
4. The installation at 30 steps took about twice as long with the proof (18.8 s against 10.7 s, 25.3 s against 9.5 s, and 22.5 s in a third installation);
   that is one measurement per configuration, and the cause is not traced.
   It is not `aroseIn` of the initial population: after an installation of 100 requests with 30 steps under the proof and the measurement after it,
   3,203 violations held 210 pairs of `aroseIn`, all of them with the session of alice (her 7 new requests times 30 steps),
   and the 2,993 violations of the initial population none; the session of the installer is not their `aroseIn`.
   `createViolation<R>` also fills `aroseIn` in a session that has an actor (alice has one);
   the third part of the term does not show them to that session, and the database holds its session id with each of them (see part B, point 6).
5. Alice gets the signals of the SIGNAL steps of the requests she owns with the proof (7, and 105 at 30 steps), and none without it.
   vic and the anonymous session get no signal in any configuration, so the extra read time of findings 1 is spent on rules that give them nothing.

## The regression set with the proof (part C)

`REG_HOST_COMPILER=<proof compiler> test/run-regression.sh all` with the changes of the proof, on 31 December 2026 from 10:15:
of 37 projects none failed and 27 passed, among which `actors` (82 checks) and `signal-without-role` with its asserts on the signals of Bob and Carol;
`ifc45` is a known red (#415), and 9 projects have no spec.
The second part of the term, which filters what lies with a role on the active roles of the session, breaks nothing that the set guards.

## What is not measured

- A login with SIAM; `resetSession` was measured through an expired session.
- More than one user at a time, and every configuration more than once.
- Where the extra time of an installation with the proof at 30 steps goes.
- A script whose process rules have no violation type, under the proof (the patch then does nothing, by construction; not timed).
- The probe of part B runs as a temporary project: copy `notify-probe/model` to `test/projects/zz-notify-door/model`,
  put `AMPERSAND_DOOR=proxy` in its `regression.vars`, write an `e2e/test.mjs` that sets `PROBE_MODE` (`door` or `nodoor`) and `PROBE_EXPIRY`
  and imports `notify-probe/probe.mjs`, set `session.expirationTime` in `backend/config/project.yaml` to that expiry, and run the runner with the proof compiler.
