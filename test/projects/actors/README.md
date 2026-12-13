# actors — regression vehicle

**Guards:** actors and work baskets (OK-41 and OK-42, Ampersand#1802): with the door on, a session of a visitor who presents a role of the script has the actor of that visitor, with the claims that the request brings; a violation of a process rule lies with one actor, and only the sessions of that actor, of an actor who draws from it, or with a role that maintains the rule for a work basket, get its signal.

**Origin:** prototype#590. Until then every session with a role that maintains a rule saw every violation of it.
prototype#600 (v3.3.3) added the check that concurrent requests of one client without a cookie, each of which starts a session, do not deadlock.

**Run:** `test/run-regression.sh actors`. The script needs a compiler from v6.7.0 on.
`regression.vars` switches the door on.
The spec plays the proxy and the identity service itself, as the spec of `test/projects/door` does: it sends the headers of a proxy, and it signs the tokens it sends with a key it serves on port 9473 of the host.

**Green means:**

- A visitor without a role of the script has no actor; a visitor with one has the same actor in every session, an atom that does not hold the name; the name and the e-mail address come from the headers of the proxy or from the token, and a token wins over headers that say something else.
- A violation that its causer may resolve lies with the causer, and a colleague with the same role does not see it.
  A violation that its causer may not resolve lies in the work basket of the rule, where every session with a role that maintains the rule sees it, also a role that only maintains the rule (`Auditor`) and a role that is `ISA` such a role (`Senior`).
- A user takes work from the basket, gives it to a colleague and puts it back; work cannot go to someone who may not have the role.
  A user who draws from another actor sees what lies with it, and the work stays where it lies.
- A violation that is resolved is gone with its atom; a relation with `RECORDS` holds who made the pair, and forgets it with the pair.
- The work of a user who loses the role goes back to the basket.
- A user with two roles sees the work of the active role only, and an invariant over two recorded actors (`fourEyes`) holds.
- The term after `TO` places new work: with the checker of the region, else in the basket of the region that the script declares, else in the basket of the rule; a second checker does not see the work of the first.
- With `notWithRequester`, a reviewer can make a request because the term after `TO` sends its review to the basket, and cannot take that review.
- A violation from the initial population has no causer and lies in the basket.
- 48 concurrent requests of one client with a token and no cookie all succeed: none fails with MySQL error 1213 or 1205.
