# notify-per-session-off — regression vehicle

**Guards:** who gets the signal of a violation, with the door off (prototype#639, Ampersand 7.2.0): no session has an actor, and a session gets only the signals of the violations that arose in it, whichever role it makes active.

**Origin:** prototype#639; the model of `test/projects/notify-per-session` (`regression.conf`), without its `regression.vars`.

**Run:** `test/run-regression.sh notify-per-session-off`. The script needs a compiler from v7.2.0 on.

**Green means:**

- A session that makes a request without an amount gets `hasAmount` for it, and the violation records the session it arose in.
- A second session with Employee, then Anonymous, then Visitor active (`PATCH app/roles`) does not get it.
- The first session still gets it afterwards.
