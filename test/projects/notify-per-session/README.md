# notify-per-session — regression vehicle

**Guards:** who gets the signal of a violation, with the door on (prototype#639, Ampersand 7.2.0): a session without an actor gets only the signals of the violations that arose in it, also when its active role maintains the rule; a session with an actor gets the work of its active role and the violations that lie with its actor, also of a rule that no role maintains; a session with an actor that causes a violation gets no signal of it unless it lies with that session, and the violation records no session.

**Origin:** prototype#639: signals of a rule that no role maintains reached no session, because the framework gave a session only the rules that its active role maintains.

**Run:** `test/run-regression.sh notify-per-session`. The script needs a compiler from v7.2.0 on, and the door (`AMPERSAND_DOOR=proxy` in `regression.vars`), so that a visitor has an actor.
`test/projects/notify-per-session-off` runs the same model without the door.

The model has two process rules.
`hasAmount` lies with the roles Employee and Anonymous, so an anonymous session has an active role that maintains it.
`approved` has `SIGNAL approved TO SRC;owner` and no role, so its violation lies with the owner of a request.
The spec reads the column `PrototypeContext.aroseIn` of the table `Violation` in the database, because a script may not name that relation.

**Green means:**

- An anonymous session that makes a request without an amount gets `hasAmount` for it, and a second anonymous session does not.
- The violation records the session it arose in.
- erin (Employee) gets `hasAmount` for that request.
- vic (Visitor) makes a request owned by erin; the transaction commits, both violations exist, neither records a session, and vic gets no signal of them.
- erin gets `approved` and `hasAmount` for it, bob (Employee) only `hasAmount`.
- For a request that erin makes, owned by bob, erin gets only `hasAmount` and bob gets both.
